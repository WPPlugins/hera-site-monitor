<?php
/**
 * Settings: which pages the page checks load, the early error catcher and
 * the HeraPress connection.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

$hsmon_pages   = (array) get_option( HSMON_Page_Check::PAGES_OPTION, array() );
$hsmon_max     = HSMON_Page_Check::max_pages() - 1;
$hsmon_field   = HSMON_Page_Check::PAGES_OPTION . '[]';
$hsmon_suggest = HSMON_Page_Picker::suggestions( $hsmon_pages );
?>
<div class="wrap hsmon-wrap">
	<?php
	$hsmon_head = array(
		'screen' => HSMON_Admin::SETTINGS_PAGE,
		'title'  => __( 'Site Monitor Settings', 'hera-site-monitor' ),
		'help'   => 'https://herapress.com/docs/site-monitor-page-checks/',
	);
	require HSMON_PLUGIN_DIR . 'admin/views/part-head.php';
	?>

	<?php
	// All of them, WordPress's own "Settings saved." included: on a screen outside the Settings menu WordPress does not print it.
	settings_errors();
	$hsmon_notice = HSMON_Admin::current_notice();
	?>
	<?php if ( $hsmon_notice ) : ?>
		<div class="notice notice-<?php echo esc_attr( $hsmon_notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $hsmon_notice[1] ); ?><?php HSMON_Admin::notice_link( $hsmon_notice ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
		<?php settings_fields( HSMON_Admin::SETTINGS_PAGE ); ?>

		<h2><?php esc_html_e( 'Page checks', 'hera-site-monitor' ); ?></h2>
		<p><?php esc_html_e( 'Every hour the site requests these pages as a logged-out visitor, then their own stylesheets and scripts, and looks for signs that a page is broken.', 'hera-site-monitor' ); ?></p>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Home page', 'hera-site-monitor' ); ?></th>
				<td><code><?php echo esc_html( home_url( '/' ) ); ?></code><p class="description"><?php esc_html_e( 'Always checked.', 'hera-site-monitor' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'More pages to check', 'hera-site-monitor' ); ?></th>
				<td>
					<div class="hsmon-picker">
						<?php /* translators: 1: pages chosen, 2: most pages that can be chosen. */ ?>
						<p class="hsmon-picker__count" aria-live="polite"><?php echo esc_html( sprintf( __( '%1$s of %2$s chosen', 'hera-site-monitor' ), number_format_i18n( count( $hsmon_pages ) ), number_format_i18n( $hsmon_max ) ) ); ?></p>
						<div class="hsmon-picker__search" hidden>
							<label class="screen-reader-text" for="hsmon-find"><?php esc_html_e( 'Find a page to add', 'hera-site-monitor' ); ?></label>
							<input type="search" id="hsmon-find" class="regular-text" autocomplete="off" placeholder="<?php esc_attr_e( 'Search pages, posts and products', 'hera-site-monitor' ); ?>" />
							<ul class="hsmon-picker__results" hidden></ul>
						</div>
						<ul class="hsmon-picker__list hsmon-picker__chosen">
							<?php foreach ( $hsmon_pages as $hsmon_page ) : ?>
								<li><label><input type="checkbox" name="<?php echo esc_attr( $hsmon_field ); ?>" value="<?php echo esc_attr( HSMON_Page_Check::display_address( $hsmon_page ) ); ?>" checked /> <span class="hsmon-picker__address"><?php echo esc_html( HSMON_Page_Check::display_address( $hsmon_page ) ); ?></span></label></li>
							<?php endforeach; ?>
						</ul>
						<?php if ( $hsmon_suggest ) : ?>
							<p class="hsmon-picker__label"><?php esc_html_e( 'Suggested, one page of each kind:', 'hera-site-monitor' ); ?></p>
							<ul class="hsmon-picker__list hsmon-picker__suggest">
								<?php foreach ( $hsmon_suggest as $hsmon_page ) : ?>
									<li><label><input type="checkbox" name="<?php echo esc_attr( $hsmon_field ); ?>" value="<?php echo esc_attr( $hsmon_page['address'] ); ?>" /> <span class="hsmon-picker__kind"><?php echo esc_html( $hsmon_page['label'] ); ?></span> <span class="hsmon-picker__address"><?php echo esc_html( $hsmon_page['address'] ); ?></span></label></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<p class="hsmon-picker__add">
							<label for="hsmon-add"><?php esc_html_e( 'Add an address', 'hera-site-monitor' ); ?></label>
							<input type="text" id="hsmon-add" name="<?php echo esc_attr( $hsmon_field ); ?>" class="regular-text code" placeholder="/contact/" />
						</p>
						<p class="hsmon-picker__full" hidden><?php esc_html_e( 'That is the most pages a check loads. Untick one to add another.', 'hera-site-monitor' ); ?></p>
						<p class="description"><?php esc_html_e( 'The cart page of a WooCommerce store is always checked too. Each check loads every page and its files on your own server, every hour, so the list stays short. Pages built from the same template break together: one page of each kind is enough.', 'hera-site-monitor' ); ?></p>
					</div>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Errors while plugins load', 'hera-site-monitor' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Catch errors earlier', 'hera-site-monitor' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( HSMON_Early::OPTION ); ?>" value="yes" <?php checked( HSMON_Early::enabled() ); ?> <?php disabled( ! HSMON_Early::can_change() ); ?> />
						<?php esc_html_e( 'Also record PHP fatal errors raised while WordPress loads the plugins that come before Hera Site Monitor', 'hera-site-monitor' ); ?>
					</label>
					<p class="description">
						<?php
						printf(
							esc_html(
								is_multisite()
								/* translators: 1: file name, 2: folder name. */
								? __( 'This copies one small file, %1$s, into %2$s. WordPress loads it before the other plugins, and on the sites of this network where this box is ticked it keeps a fatal error raised while they load, for Hera Site Monitor to record. It is removed when Hera Site Monitor is deactivated for the whole network or deleted, and copied back once Hera Site Monitor is active again and a network administrator opens the dashboard of a site where this box is ticked.', 'hera-site-monitor' )
								/* translators: 1: file name, 2: folder name. */
								: __( 'This copies one small file, %1$s, into %2$s. WordPress loads it before the other plugins, and it keeps a fatal error raised while they load, for Hera Site Monitor to record. It is removed when you untick this box, deactivate Hera Site Monitor or delete it, and copied back when you activate Hera Site Monitor again while this box is ticked.', 'hera-site-monitor' )
							),
							'<code>' . esc_html( HSMON_Early::FILE ) . '</code>',
							'<code>wp-content/mu-plugins</code>'
						);
						?>
					</p>
					<?php if ( ! HSMON_Early::can_change() ) : ?>
						<p class="description"><?php esc_html_e( 'Only an administrator who can install plugins can change this. On a multisite network, that is a network administrator.', 'hera-site-monitor' ); ?></p>
					<?php endif; ?>
					<?php if ( HSMON_Early::enabled() && HSMON_Early::is_installed() ) : ?>
						<p class="hsmon-early-status hsmon-early-status--on"><?php esc_html_e( 'On: fatal errors raised while plugins load are recorded.', 'hera-site-monitor' ); ?></p>
					<?php elseif ( HSMON_Early::enabled() ) : ?>
						<p class="hsmon-early-status hsmon-early-status--failed"><?php echo esc_html( HSMON_Early::why_missing() ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<?php submit_button(); ?>
	</form>

	<h2><?php esc_html_e( 'HeraPress', 'hera-site-monitor' ); ?></h2>
	<?php if ( HSMON_Connection::is_connected() ) : ?>
		<?php
		$hsmon_connection  = HSMON_Connection::get();
		$hsmon_environment = isset( $hsmon_connection['environment'] ) ? $hsmon_connection['environment'] : '';
		$hsmon_parts       = array( (string) wp_parse_url( ! empty( $hsmon_connection['site_url'] ) ? $hsmon_connection['site_url'] : home_url(), PHP_URL_HOST ) );
		if ( ! empty( $hsmon_connection['plan_name'] ) ) {
			/* translators: %s: plan name, such as Free. */
			$hsmon_parts[] = sprintf( __( '%s plan', 'hera-site-monitor' ), $hsmon_connection['plan_name'] );
		}
		$hsmon_parts[] = HSMON_Admin::environment_title( $hsmon_environment );
		$hsmon_facts   = implode( ' - ', $hsmon_parts );
		if ( ! empty( $hsmon_connection['connected_at'] ) ) {
			/* translators: 1: the site, its plan and kind, such as "example.com - Free plan - Live site", 2: a date. */
			$hsmon_facts = sprintf( __( '%1$s (connected on %2$s)', 'hera-site-monitor' ), $hsmon_facts, wp_date( get_option( 'date_format' ), (int) $hsmon_connection['connected_at'] ) );
		}
		$hsmon_hub    = HSMON_Connection::state();
		$hsmon_queued = count( HSMON_Outbox::pending() );
		?>
		<div class="hsmon-card" id="hsmon-connection">
			<div class="hsmon-card__head">
				<span class="hsmon-mark hsmon-mark--small" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Connected to HeraPress', 'hera-site-monitor' ); ?></h3>
				<span class="hsmon-label hsmon-label--ok hsmon-card__state"><?php esc_html_e( 'Connected', 'hera-site-monitor' ); ?></span>
			</div>
			<p class="hsmon-connection__facts"><?php echo esc_html( $hsmon_facts ); ?></p>
			<p class="hsmon-connection__meta">
				<?php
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
				if ( in_array( $hsmon_environment, array( 'local', 'staging' ), true ) ) {
					echo ' ';
					// The 3 free sites are the free plan's; a paid plan counts its sites its own way.
					HSMON_Connection::on_free_plan() ? esc_html_e( 'HeraPress sees this as a local or staging site, so it does not count towards your 3 free sites.', 'hera-site-monitor' ) : esc_html_e( 'HeraPress sees this as a local or staging site.', 'hera-site-monitor' );
				}
				?>
			</p>
			<?php
			$hsmon_moved = HSMON_Connection::moved();
			$hsmon_as    = HSMON_Connection::connected_address();
			?>
			<?php if ( $hsmon_moved ) : ?>
				<p class="hsmon-hub__moved">
					<span class="hsmon-label hsmon-label--warning"><?php esc_html_e( 'Copy of another site', 'hera-site-monitor' ); ?></span>
					<?php echo esc_html( HSMON_Connection::moved_note() ); ?>
				</p>
			<?php endif; ?>
			<p class="hsmon-card__actions">
				<a class="button button-primary" href="<?php echo esc_url( HSMON_Connection::dashboard_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open in HeraPress', 'hera-site-monitor' ); ?></a>
			</p>
			<div class="hsmon-danger">
				<div class="hsmon-danger__text">
					<h4><?php esc_html_e( 'Disconnect', 'hera-site-monitor' ); ?></h4>
					<?php if ( $hsmon_moved ) : ?>
						<?php /* translators: %s: the address the site was connected with, such as example.com. */ ?>
						<p><?php echo esc_html( sprintf( __( 'On this copy, Disconnect forgets the connection and tells HeraPress nothing, so %s stays connected and monitored.', 'hera-site-monitor' ), $hsmon_as ) ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( "Disconnecting stops the checks from outside, the screenshots and the alerts, and the site stops sending to HeraPress. HeraPress keeps this site's approved looks and latest screenshots for 30 days in case you connect it again with the same account, then deletes them. You can delete them sooner from this site's page in your HeraPress dashboard.", 'hera-site-monitor' ); ?></p>
					<?php endif; ?>
				</div>
				<?php
				$hsmon_confirm = $hsmon_moved
					/* translators: %s: the address the site was connected with, such as example.com. */
					? sprintf( __( 'Forget the connection on this copy? %s stays connected to HeraPress.', 'hera-site-monitor' ), $hsmon_as )
					/* translators: %s: the site's address, such as example.com. */
					: sprintf( __( "Disconnect %s from HeraPress? Checks from outside, screenshots and alerts stop now. HeraPress keeps this site's approved looks and latest screenshots for 30 days in case you connect it again with the same account, then deletes them.", 'hera-site-monitor' ), $hsmon_parts[0] );
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hsmon-disconnect" data-hsmon-confirm="<?php echo esc_attr( $hsmon_confirm ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( HSMON_Connection::DISCONNECT_ACTION ); ?>" />
					<?php wp_nonce_field( HSMON_Connection::DISCONNECT_ACTION ); ?>
					<?php submit_button( __( 'Disconnect', 'hera-site-monitor' ), 'secondary hsmon-danger__button', 'hsmon-disconnect', false ); ?>
				</form>
			</div>
		</div>
	<?php else : ?>
		<?php $hsmon_hub = HSMON_Connection::state(); ?>
		<div class="hsmon-card" id="hsmon-connection">
			<div class="hsmon-card__head">
				<span class="hsmon-mark hsmon-mark--small" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'HeraPress', 'hera-site-monitor' ); ?></h3>
				<span class="hsmon-label hsmon-label--off hsmon-card__state"><?php esc_html_e( 'Not connected', 'hera-site-monitor' ); ?></span>
			</div>
			<?php if ( isset( $hsmon_hub['ended_by'] ) && 'hub' === $hsmon_hub['ended_by'] ) : ?>
				<p class="hsmon-hub__ended"><?php esc_html_e( "HeraPress ended this site's connection: it was disconnected from the HeraPress dashboard, or HeraPress had not heard from it for 30 days. Connect again to resume.", 'hera-site-monitor' ); ?></p>
			<?php endif; ?>
			<p><?php esc_html_e( 'Nothing is sent to HeraPress until you connect. A free HeraPress account adds what only a check from outside can see: uptime every 5 minutes, daily screenshots of the home page on desktop and mobile, and alerts by email.', 'hera-site-monitor' ); ?></p>
			<div class="hsmon-card__actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( HSMON_Connection::CONNECT_ACTION ); ?>" />
					<?php wp_nonce_field( HSMON_Connection::CONNECT_ACTION ); ?>
					<?php submit_button( __( 'Connect to HeraPress', 'hera-site-monitor' ), 'primary', 'hsmon-connect', false ); ?>
				</form>
				<a href="https://herapress.com/docs/site-monitor-connect-to-herapress/" target="_blank" rel="noopener"><?php esc_html_e( 'What is sent', 'hera-site-monitor' ); ?></a>
			</div>
		</div>
	<?php endif; ?>
</div>
