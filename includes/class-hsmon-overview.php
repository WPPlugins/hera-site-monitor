<?php
/**
 * What the Site Monitor screen shows, worked out from what the plugin stored:
 * the status word and the sentence that opens the screen, the tiles, the
 * problems as records, the page rows and the timeline of changes.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the overview's data; the view only prints it.
 */
class HSMON_Overview {

	/**
	 * Views of the problem list.
	 */
	const VIEWS = array( 'attention', 'ignored', 'fixed' );

	/**
	 * Problems on one page of the list.
	 */
	const PROBLEMS_PER_PAGE = 10;

	/**
	 * Changes on one page of the Changes screen.
	 */
	const CHANGES_PER_PAGE = 20;

	/**
	 * The screens of the Screenshots card, as height over width: the windows
	 * HeraPress takes its captures in, 1366 by 900 and 390 by 844.
	 */
	const SCREEN_RATIO = array(
		'desktop' => 900 / 1366,
		'mobile'  => 844 / 390,
	);

	/**
	 * HeraPress's capture limit, in CSS pixels of a page's height.
	 */
	const MAX_PAGE_HEIGHT = 15000;

	/**
	 * How wide HeraPress's preview of a whole page (image_url) is at most,
	 * in pixels. It is never enlarged.
	 */
	const PREVIEW_WIDTH = 720;

	/**
	 * How wide the laptop frame's screen is drawn at each window width, so a
	 * browser loads the preview on a normal screen and the full capture on a
	 * 2x one. It follows .hsmon-devpanel, .hsmon-devpanel__stage,
	 * .hsmon-device--desktop and .hsmon-laptop__lid in hsmon-admin.css (88% of
	 * the frame less 28 px, the frame at most 760 px, beside the details once
	 * the panel is 828 px wide and above them before) and the admin menu and
	 * margins of WordPress at each width: keep it in step with them.
	 */
	const DESKTOP_SIZES = '(min-width: 1369px) 641px, (min-width: 1080px) calc(88vw - 563px), (min-width: 1061px) 641px, (min-width: 961px) calc(88vw - 292px), (min-width: 956px) calc(88vw - 454px), (min-width: 937px) 641px, (min-width: 783px) calc(88vw - 183px), (min-width: 601px) calc(88vw - 134px), calc(88vw - 98px)';

	/**
	 * The page on herapress.com that says how to let HeraPress, and the site's
	 * own page checks, through a firewall or a bot check.
	 */
	const ALLOW_URL = 'https://herapress.com/allowlist/';

	/**
	 * Page check findings that a firewall, a bot check or a security rule
	 * causes, which that page helps with.
	 */
	const ALLOW_KINDS = array( 'challenge', 'blocked', 'unexpected' );

	/**
	 * What HeraPress names as having answered instead of a page when a bot
	 * check or a firewall stood in the way (a screenshot's reason).
	 */
	const BLOCKED_REASONS = array( 'challenge_page', 'cloudflare_challenge', 'rate_limited', 'http_403' );

	/**
	 * A screenshot that reads as a broken page: a confirmed look much
	 * shorter than the approved look, which HeraPress sends at once.
	 */
	const BROKEN = array(
		'verdict' => 'changed',
		'change'  => 'break',
	);

	/**
	 * Everything the overview prints.
	 *
	 * @param string $view  One of self::VIEWS.
	 * @param int    $paged Page of the problem list, from 1.
	 * @return array<string, mixed>
	 */
	public static function build( $view, $paged = 1 ) {
		$view      = in_array( $view, self::VIEWS, true ) ? $view : 'attention';
		$attention = HSMON_Events::listing( 'attention', 100 );
		$current   = array_values( array_filter( $attention, array( 'HSMON_Events', 'is_current' ) ) );
		$status    = (array) get_option( HSMON_Page_Check::STATUS_OPTION, array() );
		$pages     = self::page_rows( $status );
		$timeline  = self::timeline( array_merge( $attention, HSMON_Events::listing( 'fixed', 50 ) ) );
		$outside   = self::outside();
		$paused    = HSMON_Maintenance::current();

		$counts  = HSMON_Events::view_counts();
		$pager   = self::pager( $counts[ $view ], self::PROBLEMS_PER_PAGE, $paged );
		$verdict = self::verdict( $current, $pages, $status, $outside, $paused );

		return array(
			'status'       => self::status( $current, $pages, $outside, $paused ),
			'verdict'      => $verdict,
			'verdict_help' => self::verdict_help( $verdict, $outside ),
			'outside'      => $outside,
			'checked_at'   => isset( $status['checked_at'] ) ? (int) $status['checked_at'] : 0,
			'next'         => HSMON_Page_Check::next_run(),
			'tiles'        => self::tiles( $current, $pages, $timeline, $paused ),
			'shots'        => self::screenshots(),
			'view'         => $view,
			'counts'       => $counts,
			'problems'     => array_map( array( __CLASS__, 'problem' ), HSMON_Events::listing( $view, self::PROBLEMS_PER_PAGE, $pager['offset'] ) ),
			'pager'        => $pager,
		);
	}

	/**
	 * The Screenshots card under the tiles: HeraPress's latest captures of the
	 * home page, one device at a time under a Desktop and a Mobile tab, the
	 * desktop one in a laptop frame and the phone one in a phone frame, and
	 * Take new screenshots. The tab open on load is the device whose
	 * capture looks broken, else the one whose capture changed, else the first
	 * HeraPress could not compare, else Desktop. Null until HeraPress's first results are in, and for a local
	 * site, which it does not check from outside.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function screenshots() {
		$monitor = HSMON_Connection::monitor();
		if ( null === $monitor || null === $monitor['uptime'] ) {
			return null;
		}
		$shots   = is_array( $monitor['screenshots'] ) ? $monitor['screenshots'] : array(
			'per_day'   => 0,
			'to_review' => 0,
			'latest'    => array(),
		);
		$now     = isset( $shots['capture_now'] ) ? $shots['capture_now'] : array(
			'requested_at'    => 0,
			'next_allowed_at' => 0,
			'remaining_today' => null,
		);
		$waiting = HSMON_Connection::capture_waiting();

		$home   = array(
			'desktop' => null,
			'mobile'  => null,
		);
		$others = array();
		foreach ( $shots['latest'] as $shot ) {
			if ( '/' === $shot['page'] && null === $home[ $shot['device'] ] ) {
				$home[ $shot['device'] ] = $shot;
				continue;
			}
			$others[] = array(
				/* translators: 1: a page, such as Home page or /shop/, 2: Desktop or Mobile. */
				'name'    => sprintf( _x( '%1$s, %2$s', 'a page and a device', 'hera-site-monitor' ), '/' === $shot['page'] ? __( 'Home page', 'hera-site-monitor' ) : $shot['page'], 'mobile' === $shot['device'] ? __( 'Mobile', 'hera-site-monitor' ) : __( 'Desktop', 'hera-site-monitor' ) ),
				'thumb'   => $shot['thumb_url'],
				'label'   => self::shot_label( $shot ),
				'note'    => self::review_note( $shot ),
				'review'  => $shot['review_url'],
				'changed' => 'changed' === $shot['verdict'],
			);
		}

		$screens = array();
		foreach ( $home as $device => $shot ) {
			$screens[ $device ] = self::screen( $device, $shot, $waiting );
		}
		$taken  = array_values( array_filter( $home ) );
		$unseen = $taken && count( $taken ) === count( wp_list_filter( $taken, array( 'verdict' => 'could_not_see' ) ) );

		$open = 'desktop';
		foreach ( array( self::BROKEN, array( 'verdict' => 'changed' ), array( 'verdict' => 'could_not_see' ) ) as $match ) {
			$found = array_keys( wp_list_filter( array_filter( $home ), $match ) );
			if ( $found ) {
				$open = $found[0];
				break;
			}
		}

		$label = array();
		if ( self::broken_shots( $shots['latest'] ) ) {
			$label = array( __( 'A page looks broken', 'hera-site-monitor' ), 'critical' );
		} elseif ( $shots['to_review'] > 0 ) {
			/* translators: %s: number of screenshots. */
			$label = array( sprintf( _n( '%s change to review', '%s changes to review', $shots['to_review'], 'hera-site-monitor' ), number_format_i18n( $shots['to_review'] ) ), 'warning' );
		} elseif ( $unseen ) {
			$label = self::shot_label( $taken[0] );
		}

		$help = array();
		if ( $waiting ) {
			$say = __( 'Taking new screenshots of the home page. They usually show here within 2 minutes.', 'hera-site-monitor' );
		} elseif ( ! $taken ) {
			$say = __( 'No screenshot yet. The first ones are taken within a day.', 'hera-site-monitor' );
		} elseif ( $unseen && in_array( $taken[0]['reason'], array( 'maintenance_page', 'maintenance' ), true ) ) {
			$say = __( 'HeraPress saw a maintenance page, so it kept one screen of it and compared nothing. The approved look stays as it was.', 'hera-site-monitor' );
		} elseif ( $unseen && 'coming_soon' === $taken[0]['reason'] ) {
			$say = __( 'HeraPress saw a coming soon page, so it kept one screen of it and compared nothing. The approved look stays as it was.', 'hera-site-monitor' );
		} elseif ( $unseen ) {
			$say  = __( 'HeraPress could not see the home page itself, so it kept one screen of what it saw and compared nothing. The approved look stays as it was.', 'hera-site-monitor' );
			$help = array_filter( $taken, array( __CLASS__, 'blocked_shot' ) ) ? self::outside_help() : array();
		} else {
			$say = __( 'The home page as visitors see it, taken from outside by HeraPress every day on a desktop screen and a phone.', 'hera-site-monitor' );
		}

		$later = $now['next_allowed_at'] > time();
		$none  = 0 === $now['remaining_today'];
		/* translators: %s: number of times. */
		$left = null === $now['remaining_today'] ? '' : sprintf( _n( '%s left today.', '%s left today.', $now['remaining_today'], 'hera-site-monitor' ), number_format_i18n( $now['remaining_today'] ) );
		if ( $waiting ) {
			$note = $left;
		} elseif ( $later ) {
			/* translators: %s: when, such as "Today, 9:12 am". */
			$note = trim( sprintf( __( 'Available again %s.', 'hera-site-monitor' ), self::when( $now['next_allowed_at'] ) ) . ' ' . $left );
		} elseif ( $none ) {
			$note = $left;
		} else {
			$note = trim( __( 'Within about 2 minutes.', 'hera-site-monitor' ) . ' ' . $left );
		}

		$last    = $taken ? max( wp_list_pluck( $taken, 'captured_at' ) ) : 0;
		$per_day = isset( $shots['per_day'] ) ? (int) $shots['per_day'] : 0;
		$checked = '';
		if ( $last && $per_day > 1 ) {
			/* translators: 1: how many times a day, 2: when, such as "Today, 6:12 am". */
			$checked = sprintf( _n( 'Checked %1$s time a day. Last check %2$s.', 'Checked %1$s times a day. Last check %2$s.', $per_day, 'hera-site-monitor' ), number_format_i18n( $per_day ), self::when( $last ) );
		} elseif ( $last ) {
			/* translators: %s: when, such as "Today, 6:12 am". */
			$checked = sprintf( __( 'Checked daily. Last check %s.', 'hera-site-monitor' ), self::when( $last ) );
		}

		return array(
			'label'   => $label,
			'say'     => $say,
			'help'    => $help,
			'waiting' => $waiting,
			'open'    => $open,
			'screens' => $screens,
			'others'  => $others,
			'take'    => array(
				'disabled' => $waiting || $later || $none,
				'note'     => $note,
			),
			'boxes'   => (bool) array_filter( wp_list_pluck( $screens, 'boxes' ) ),
			'marks'   => (bool) array_filter( wp_list_pluck( $screens, 'marks' ) ),
			'checked' => $checked,
		);
	}

	/**
	 * One device of the Screenshots card: the chip on its tab, its screen and
	 * the details beside it. With the whole page (image_url) a page longer
	 * than the screen scrolls, and a changed capture shows its boxes, their
	 * marks on the scroll track and where Show the change takes the screen;
	 * without it the screen shows the first screen only (thumb_url). A capture
	 * HeraPress could not compare is one screen and never scrolls. A desktop
	 * capture wider than the preview also offers its full capture
	 * (full_url) to a 2x screen.
	 *
	 * @param string     $device  desktop or mobile.
	 * @param array|null $shot    The latest capture of the home page on that device.
	 * @param bool       $waiting Whether new screenshots are on their way.
	 * @return array<string, mixed>
	 */
	private static function screen( $device, $shot, $waiting ) {
		$desktop = 'desktop' === $device;
		$screen  = array(
			'device' => $device,
			'name'   => $desktop ? __( 'Desktop', 'hera-site-monitor' ) : __( 'Mobile', 'hera-site-monitor' ),
			'kind'   => 'empty',
			'empty'  => $desktop ? __( 'Desktop screenshot comes here', 'hera-site-monitor' ) : __( 'Mobile screenshot comes here', 'hera-site-monitor' ),
			'busy'   => $waiting,
			'src'    => '',
			'srcset' => array(),
			'sizes'  => '',
			'width'  => 0,
			'height' => 0,
			'alt'    => '',
			'press'  => $desktop ? __( 'Desktop screenshot. Scroll through the whole page', 'hera-site-monitor' ) : __( 'Mobile screenshot. Scroll through the whole page', 'hera-site-monitor' ),
			'track'  => '',
			'boxes'  => array(),
			'marks'  => array(),
			'jumps'  => array(),
			'label'  => array(),
			'chip'   => array(),
			'say'    => $desktop ? __( 'No screenshot on a desktop screen yet.', 'hera-site-monitor' ) : __( 'No screenshot on a phone yet.', 'hera-site-monitor' ),
			'help'   => array(),
			'rows'   => array(),
			'main'   => array(),
			'full'   => '',
			'note'   => '',
		);
		if ( null === $shot ) {
			return $screen;
		}

		$image   = $shot['image_url'];
		$width   = $shot['image_width'];
		$height  = $shot['image_height'];
		$whole   = '' !== $image && $width > 0 && $height > 0;
		$tall    = $whole ? $height / $width : 0;
		$ratio   = self::SCREEN_RATIO[ $device ];
		$unseen  = 'could_not_see' === $shot['verdict'];
		$changed = 'changed' === $shot['verdict'];

		$screen['label'] = self::shot_label( $shot );
		$screen['empty'] = '';
		$screen['src']   = '' !== $image ? $image : $shot['thumb_url'];
		if ( '' !== $screen['src'] ) {
			$screen['kind'] = $tall > $ratio && ! $unseen && ! $waiting ? 'scroll' : 'still';
		} else {
			// HeraPress sent no link, or one to another host, which the copy dropped.
			$screen['empty'] = __( 'No picture for this screenshot.', 'hera-site-monitor' );
		}
		if ( 'scroll' === $screen['kind'] ) {
			$screen['track'] = 'height:' . self::percent( $ratio / $tall );
		}
		if ( $whole ) {
			$screen['width']  = $width;
			$screen['height'] = $height;
		}
		if ( $whole && $desktop && '' !== $shot['full_url'] && $width > self::PREVIEW_WIDTH ) {
			$screen['srcset'] = array(
				array( $image, self::PREVIEW_WIDTH ),
				array( $shot['full_url'], $width ),
			);
			$screen['sizes']  = self::DESKTOP_SIZES;
		}

		$jumps = array();
		if ( $whole && $changed ) {
			foreach ( $shot['regions'] as $box ) {
				$x = min( $box['x'], $width );
				$y = min( $box['y'], $height );
				$w = min( $box['w'], $width - $x );
				$h = min( $box['h'], $height - $y );
				if ( $w < 1 || $h < 1 ) {
					continue;
				}
				$screen['boxes'][] = 'left:' . self::percent( $x / $width ) . ';top:' . self::percent( $y / $height ) . ';width:' . self::percent( $w / $width ) . ';height:' . self::percent( $h / $height );
				if ( 'scroll' === $screen['kind'] ) {
					// A mark stays visible on the track however small its box.
					$screen['marks'][] = 'top:' . self::percent( $y / $height ) . ';height:' . self::percent( max( $h / $height, 0.01 ) );
					// Where the page stops for Show the change, as the share of its scroll: the box in the
					// middle of the screen, or a box taller than the screen at its top.
					$share   = $ratio / $tall;
					$at      = $h / $height >= $share ? $y / $height - 0.04 * $share : ( $y + $h / 2 ) / $height - $share / 2;
					$jumps[] = array( $y, self::percent( $at / ( 1 - $share ) ) );
				}
			}
		}
		usort(
			$jumps,
			function ( $a, $b ) {
				return $a[0] - $b[0];
			}
		);
		$screen['jumps'] = array_values( array_unique( wp_list_pluck( $jumps, 1 ) ) );

		if ( $unseen ) {
			$screen['alt'] = $desktop
				/* translators: %s: what HeraPress saw instead of the page, such as Maintenance page. */
				? sprintf( __( 'What HeraPress saw on a desktop screen: %s', 'hera-site-monitor' ), $screen['label'][0] )
				/* translators: %s: what HeraPress saw instead of the page, such as Maintenance page. */
				: sprintf( __( 'What HeraPress saw on a phone: %s', 'hera-site-monitor' ), $screen['label'][0] );
		} elseif ( $whole ) {
			$screen['alt'] = $desktop
				/* translators: %s: a width in pixels, such as 1,366. */
				? sprintf( __( 'The home page on a desktop screen, %s pixels wide', 'hera-site-monitor' ), number_format_i18n( $width ) )
				/* translators: %s: a width in pixels, such as 390. */
				: sprintf( __( 'The home page on a phone, %s pixels wide', 'hera-site-monitor' ), number_format_i18n( $width ) );
		} else {
			$screen['alt'] = $desktop ? __( 'The top of the home page on a desktop screen', 'hera-site-monitor' ) : __( 'The top of the home page on a phone', 'hera-site-monitor' );
		}

		$areas  = count( $whole ? $screen['boxes'] : $shot['regions'] );
		$broken = $changed && isset( $shot['change'] ) && 'break' === $shot['change'];
		if ( $broken ) {
			$screen['chip'] = array( __( 'Looks broken', 'hera-site-monitor' ), 'critical' );
		} elseif ( $changed ) {
			// The areas that changed, as the screenshot's regions count them; the card's title counts screenshots to review.
			/* translators: %s: number of areas that changed. */
			$screen['chip'] = array( $areas ? sprintf( _n( '%s area', '%s areas', $areas, 'hera-site-monitor' ), number_format_i18n( $areas ) ) : __( 'Changed', 'hera-site-monitor' ), 'warning' );
		} elseif ( $unseen ) {
			$screen['chip'] = self::shot_label( $shot, true );
		} elseif ( 'baseline' === $shot['verdict'] ) {
			$screen['chip'] = array( __( 'Approved', 'hera-site-monitor' ), 'ok' );
		} else {
			$screen['chip'] = array( __( 'Matches', 'hera-site-monitor' ), 'ok' );
		}

		$reason = isset( $shot['reason'] ) ? (string) $shot['reason'] : '';
		if ( $unseen && in_array( $reason, array( 'maintenance_page', 'maintenance' ), true ) ) {
			$screen['say'] = __( 'HeraPress saw a maintenance page instead of the home page, so it compared nothing and kept the approved look.', 'hera-site-monitor' );
		} elseif ( $unseen && 'coming_soon' === $reason ) {
			$screen['say'] = __( 'HeraPress saw a coming soon page instead of the home page, so it compared nothing and kept the approved look.', 'hera-site-monitor' );
		} elseif ( $unseen ) {
			$screen['say']  = __( 'HeraPress could not see the home page itself, so it compared nothing and kept the approved look.', 'hera-site-monitor' );
			$screen['help'] = self::blocked_shot( $shot ) ? self::outside_help() : array();
		} elseif ( $broken ) {
			$screen['say'] = $desktop ? __( 'The page looks broken on a desktop screen: it is much shorter than the approved look, as when an error stops a page halfway.', 'hera-site-monitor' ) : __( 'The page looks broken on a phone: it is much shorter than the approved look, as when an error stops a page halfway.', 'hera-site-monitor' );
		} elseif ( $changed && $screen['boxes'] ) {
			$screen['say'] = $desktop
				/* translators: %s: number of areas. */
				? sprintf( _n( '%s area changed on a desktop screen since the approved look, boxed in red.', '%s areas changed on a desktop screen since the approved look, boxed in red.', count( $screen['boxes'] ), 'hera-site-monitor' ), number_format_i18n( count( $screen['boxes'] ) ) )
				/* translators: %s: number of areas. */
				: sprintf( _n( '%s area changed on a phone since the approved look, boxed in red.', '%s areas changed on a phone since the approved look, boxed in red.', count( $screen['boxes'] ), 'hera-site-monitor' ), number_format_i18n( count( $screen['boxes'] ) ) );
		} elseif ( $changed ) {
			$screen['say'] = $desktop ? __( 'Something changed on a desktop screen since the approved look.', 'hera-site-monitor' ) : __( 'Something changed on a phone since the approved look.', 'hera-site-monitor' );
		} elseif ( 'baseline' === $shot['verdict'] ) {
			$screen['say'] = __( 'Later screenshots are compared with this one.', 'hera-site-monitor' );
		} else {
			$screen['say'] = $desktop ? __( 'Nothing has changed on a desktop screen since the approved look.', 'hera-site-monitor' ) : __( 'Nothing has changed on a phone since the approved look.', 'hera-site-monitor' );
		}

		if ( $shot['captured_at'] ) {
			$screen['rows'][] = array( __( 'Taken', 'hera-site-monitor' ), self::when( $shot['captured_at'] ) );
		}
		if ( $whole ) {
			/* translators: %s: a width in pixels, such as 1,366. */
			$wide             = sprintf( __( '%s px wide', 'hera-site-monitor' ), number_format_i18n( $width ) );
			$screen['rows'][] = array( __( 'Screen', 'hera-site-monitor' ), $wide );
		}
		$page = '';
		if ( $whole && ! $unseen && $height >= self::MAX_PAGE_HEIGHT ) {
			/* translators: %1$s: a height in pixels, 15,000. */
			$page = sprintf( __( 'This page is taller than %1$s px. HeraPress checks and shows its first %1$s px.', 'hera-site-monitor' ), number_format_i18n( self::MAX_PAGE_HEIGHT ) );
		} elseif ( $whole && 'baseline' === $shot['verdict'] ) {
			/* translators: %s: a height in pixels, such as 3,290. */
			$page = sprintf( __( '%s px tall', 'hera-site-monitor' ), number_format_i18n( $height ) );
		} elseif ( $whole && ! $unseen ) {
			/* translators: %s: a height in pixels, such as 3,290. */
			$page = sprintf( __( '%s px tall, all of it checked', 'hera-site-monitor' ), number_format_i18n( $height ) );
		}
		if ( '' !== $page ) {
			$screen['rows'][] = array( __( 'Page', 'hera-site-monitor' ), $page );
		}

		if ( '' !== $shot['review_url'] ) {
			$screen['main'] = array( $shot['review_url'], $changed ? __( 'Review in HeraPress', 'hera-site-monitor' ) : __( 'Open in HeraPress', 'hera-site-monitor' ), $changed );
		}
		$screen['full'] = $shot['full_url'];
		$screen['note'] = self::review_note( $shot );

		return $screen;
	}

	/**
	 * A share as a CSS percentage, such as 27.37%, with a point whatever the locale.
	 *
	 * @param float $share From 0 to 1.
	 * @return string
	 */
	private static function percent( $share ) {
		return number_format( 100 * max( 0, min( 1, (float) $share ) ), 2, '.', '' ) . '%';
	}

	/**
	 * Where a page of a list starts and how many pages there are.
	 *
	 * @param int $total    Items in the whole list.
	 * @param int $per_page Items on one page.
	 * @param int $paged    Page asked for, from 1; kept within the list.
	 * @return array{total: int, per_page: int, pages: int, paged: int, offset: int}
	 */
	public static function pager( $total, $per_page, $paged ) {
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$paged = min( max( 1, (int) $paged ), $pages );

		return array(
			'total'    => (int) $total,
			'per_page' => $per_page,
			'pages'    => $pages,
			'paged'    => $paged,
			'offset'   => ( $paged - 1 ) * $per_page,
		);
	}

	/**
	 * What the Page checks screen prints.
	 *
	 * @return array<string, mixed>
	 */
	public static function build_pages() {
		$status = (array) get_option( HSMON_Page_Check::STATUS_OPTION, array() );
		$pages  = self::page_rows( $status );
		$counts = array_count_values( wp_list_pluck( $pages, 'state' ) );

		return array(
			'checked_at' => isset( $status['checked_at'] ) ? (int) $status['checked_at'] : 0,
			'next'       => HSMON_Page_Check::next_run(),
			'pages'      => $pages,
			'counts'     => $counts,
			'checks'     => HSMON_Stats::week( 'checks' ),
		);
	}

	/**
	 * What the Changes screen prints: every change in the log, newest first,
	 * each with the problems that followed it.
	 *
	 * @param string $view  all, or followed for the changes a problem followed.
	 * @param int    $paged Page of the list, from 1.
	 * @return array<string, mixed>
	 */
	public static function build_changes( $view, $paged = 1 ) {
		$events  = array_merge( HSMON_Events::listing( 'attention', 100 ), HSMON_Events::listing( 'ignored', 100 ), HSMON_Events::listing( 'fixed', 100 ) );
		$entries = self::timeline( $events, 0 );
		$with    = array_values(
			array_filter(
				$entries,
				function ( $entry ) {
					return ! empty( $entry['problems'] );
				}
			)
		);

		$listed = 'followed' === $view ? $with : $entries;
		$pager  = self::pager( count( $listed ), self::CHANGES_PER_PAGE, $paged );

		return array(
			'view'     => 'followed' === $view ? 'followed' : 'all',
			'entries'  => array_slice( $listed, $pager['offset'], self::CHANGES_PER_PAGE ),
			'pager'    => $pager,
			'total'    => count( $entries ),
			'followed' => count( $with ),
			'week'     => count( self::timeline( array() ) ),
		);
	}

	/**
	 * The status word of the screen. The rule, also in the documentation:
	 * "Critical problem" while a critical problem is open, or while HeraPress
	 * finds the site down and the site's own check of its home page failed
	 * too (broken, or no answer); "Worth a look" while a problem worth a look
	 * is open, no page on the list could be checked at the last check,
	 * HeraPress could not see the site, or HeraPress alone finds it down;
	 * otherwise "All clear". While a maintenance or coming soon mode is on,
	 * only open problems count, and without one worth a look the word names
	 * the mode, in grey. Only problems seen in the last 7 days count,
	 * problems the owner chose to ignore only once they got worse, and
	 * HeraPress's view only while it is current.
	 *
	 * @param array[]    $attention   Open problems seen in the last 7 days, most serious first.
	 * @param array[]    $pages       Page rows.
	 * @param array      $outside     From self::outside().
	 * @param array|null $maintenance From HSMON_Maintenance::current().
	 * @return array{state: string, word: string}
	 */
	public static function status( array $attention, array $pages = array(), array $outside = array(), $maintenance = null ) {
		$severities = wp_list_pluck( $attention, 'severity' );
		$down       = self::down_from_outside( $pages, $outside );

		if ( in_array( 'critical', $severities, true ) || 'confirmed' === $down ) {
			return array(
				'state' => 'critical',
				'word'  => __( 'Critical problem', 'hera-site-monitor' ),
			);
		}
		$worth = array(
			'state' => 'warning',
			'word'  => __( 'Worth a look', 'hera-site-monitor' ),
		);
		// Pages that show a maintenance page on purpose, and a check from outside that sees it, say nothing.
		if ( is_array( $maintenance ) ) {
			return in_array( 'warning', $severities, true ) ? $worth : array(
				'state' => 'neutral',
				'word'  => isset( $maintenance['mode'] ) && 'coming_soon' === $maintenance['mode'] ? __( 'Coming soon mode', 'hera-site-monitor' ) : __( 'Maintenance mode', 'hera-site-monitor' ),
			);
		}
		if ( in_array( 'warning', $severities, true ) || '' !== $down || self::none_checked( $pages ) || self::not_seen( $outside ) || HSMON_Page_Check::stalled() ) {
			return $worth;
		}

		return array(
			'state' => 'ok',
			'word'  => __( 'All clear', 'hera-site-monitor' ),
		);
	}

	/**
	 * What HeraPress saw that the status counts: its uptime state, since when,
	 * and whether its copy is current (HSMON_Connection::freshness()).
	 *
	 * @return array{state: string, since: int, current: bool, fresh: array}
	 */
	public static function outside() {
		$monitor = HSMON_Connection::monitor();
		$up      = $monitor ? $monitor['uptime'] : null;
		$fresh   = HSMON_Connection::freshness();

		return array(
			'state'   => $up ? (string) $up['state'] : '',
			'since'   => $up ? (int) $up['since'] : 0,
			'current' => $fresh['current'],
			'fresh'   => $fresh,
		);
	}

	/**
	 * Whether HeraPress finds the site down, and what the site's own check of
	 * its home page says. Its "down" comes from one place outside, which can
	 * be a firewall answering the check, so it counts as serious only when
	 * the site's own check failed too: the home page was broken, or did not
	 * answer at all. A page that refused the check, sent it elsewhere or
	 * showed a maintenance page confirms nothing.
	 *
	 * @param array[] $pages   Page rows.
	 * @param array   $outside From self::outside().
	 * @return string confirmed, outside_only (the home page loaded), unknown (not checked yet, or not checked for another reason), or empty when HeraPress does not find the site down.
	 */
	private static function down_from_outside( array $pages, array $outside ) {
		if ( empty( $outside['current'] ) || ! isset( $outside['state'] ) || 'down' !== $outside['state'] ) {
			return '';
		}
		$home  = wp_list_filter( $pages, array( 'url' => home_url( '/' ) ) );
		$home  = $home ? reset( $home ) : array( 'state' => 'pending' );
		$kinds = isset( $home['kinds'] ) ? (array) $home['kinds'] : array();

		if ( 'broken' === $home['state'] || ( 'unchecked' === $home['state'] && in_array( 'unreachable', $kinds, true ) ) ) {
			return 'confirmed';
		}

		return in_array( $home['state'], array( 'pending', 'unchecked' ), true ) ? 'unknown' : 'outside_only';
	}

	/**
	 * Whether no page on the list could be checked at the last check.
	 *
	 * @param array[] $pages Page rows.
	 * @return bool
	 */
	private static function none_checked( array $pages ) {
		$checked = wp_list_filter( $pages, array( 'state' => 'pending' ), 'NOT' );

		return $checked && count( $checked ) === count( wp_list_filter( $checked, array( 'state' => 'unchecked' ) ) );
	}

	/**
	 * Whether HeraPress's current view is that it could not see the site.
	 *
	 * @param array $outside From self::outside().
	 * @return bool
	 */
	private static function not_seen( array $outside ) {
		return ! empty( $outside['current'] ) && isset( $outside['state'] ) && 'could_not_see' === $outside['state'];
	}

	/**
	 * The sentence that says HeraPress could not see the site.
	 *
	 * @return string
	 */
	private static function unseen_sentence() {
		return __( 'HeraPress could not see the site: a bot check or a firewall answered instead.', 'hera-site-monitor' );
	}

	/**
	 * The link after the sentence that opens the screen, when that sentence
	 * says HeraPress could not see the site, or that HeraPress finds the
	 * site down from outside while the site's own check of its home page did
	 * not fail, which points to a firewall. It follows a
	 * critical problem too when the sentence then says so; a maintenance mode
	 * speaks instead, and then it does not.
	 *
	 * @param string $verdict From self::verdict().
	 * @param array  $outside From self::outside().
	 * @return array{0: string, 1: string}|array{} Address and words.
	 */
	public static function verdict_help( $verdict, array $outside ) {
		if ( self::not_seen( $outside ) && false !== strpos( $verdict, self::unseen_sentence() ) ) {
			return self::outside_help();
		}
		// A down seen from outside only, while the site's own check of its home page did not fail, names a firewall.
		foreach ( self::firewall_sentences() as $sentence ) {
			if ( false !== strpos( $verdict, $sentence ) ) {
				return self::outside_help();
			}
		}

		return array();
	}

	/**
	 * The sentences that follow a down HeraPress sees from outside when the
	 * site's own check of its home page did not fail: it passed (outside_only),
	 * or there is no result yet (unknown).
	 *
	 * @return array{outside_only: string, unknown: string}
	 */
	private static function firewall_sentences() {
		return array(
			'outside_only' => __( 'The site still loads its own home page. If visitors can open the site too, a firewall or security service may be blocking HeraPress\'s checks.', 'hera-site-monitor' ),
			'unknown'      => __( 'If visitors can open the site, a firewall or security service may be blocking HeraPress\'s checks.', 'hera-site-monitor' ),
		);
	}

	/**
	 * The link to the allowlisting page where HeraPress could not see the
	 * site, or a firewall may block its checks.
	 *
	 * @return array{0: string, 1: string} Address and words.
	 */
	public static function outside_help() {
		return array( self::ALLOW_URL, __( 'How to let HeraPress through', 'hera-site-monitor' ) );
	}

	/**
	 * The link to the allowlisting page for a page check finding that a
	 * firewall or a bot check causes, or none.
	 *
	 * @param string $kind Finding kind, such as challenge.
	 * @return array{0: string, 1: string}|array{} Address and words.
	 */
	public static function check_help( $kind ) {
		return in_array( $kind, self::ALLOW_KINDS, true ) ? array( self::ALLOW_URL, __( 'How to let the check through', 'hera-site-monitor' ) ) : array();
	}

	/**
	 * Whether a screenshot HeraPress could not compare shows a bot check or a
	 * firewall's refusal.
	 *
	 * @param array $shot One of the latest screenshots in the monitor results.
	 * @return bool
	 */
	private static function blocked_shot( array $shot ) {
		return 'could_not_see' === $shot['verdict'] && isset( $shot['reason'] ) && in_array( (string) $shot['reason'], self::BLOCKED_REASONS, true );
	}

	/**
	 * The sentences that say HeraPress finds the site down.
	 *
	 * @param array  $outside From self::outside().
	 * @param string $down    From self::down_from_outside().
	 * @return string
	 */
	private static function down_sentence( array $outside, $down ) {
		$sentence = $outside['since']
			/* translators: %s: when, such as "Today, 9:12 am". */
			? sprintf( __( 'HeraPress finds the site down from outside since %s.', 'hera-site-monitor' ), self::when( $outside['since'] ) )
			: __( 'HeraPress finds the site down from outside.', 'hera-site-monitor' );

		if ( 'confirmed' === $down ) {
			return $sentence . ' ' . __( 'The site\'s own check of its home page failed too: the page was broken or did not answer.', 'hera-site-monitor' );
		}
		$firewall = self::firewall_sentences();

		return $sentence . ' ' . ( 'outside_only' === $down ? $firewall['outside_only'] : $firewall['unknown'] );
	}

	/**
	 * The sentence that says a maintenance or coming soon mode is on.
	 *
	 * @param array $maintenance From HSMON_Maintenance::current().
	 * @return string
	 */
	public static function maintenance_sentence( array $maintenance ) {
		$mode = isset( $maintenance['mode'] ) ? $maintenance['mode'] : 'maintenance';
		if ( 'core_update' === $mode ) {
			return __( 'Maintenance mode is on: WordPress is installing updates, and visitors see its maintenance message until it is done. PHP errors are still recorded.', 'hera-site-monitor' );
		}

		$said = 'coming_soon' === $mode
			? __( 'Coming soon mode is on, so visitors see a coming soon page instead of the site.', 'hera-site-monitor' )
			: __( 'Maintenance mode is on, so visitors see a maintenance page instead of the site.', 'hera-site-monitor' );
		if ( isset( $maintenance['source_type'], $maintenance['source_slug'] ) && 'plugin' === $maintenance['source_type'] && '' !== $maintenance['source_slug'] ) {
			/* translators: %s: plugin name, such as Elementor. */
			$said .= ' ' . sprintf( __( 'It was turned on in %s.', 'hera-site-monitor' ), self::source_name( 'plugin:' . $maintenance['source_slug'] ) );
		}

		return $said . ' ' . __( 'PHP errors are still recorded.', 'hera-site-monitor' );
	}

	/**
	 * The sentence that opens the screen.
	 *
	 * @param array[]    $attention   Open problems seen in the last 7 days, most serious first.
	 * @param array[]    $pages       Page rows.
	 * @param array      $status      Stored page check status.
	 * @param array      $outside     From self::outside().
	 * @param array|null $maintenance From HSMON_Maintenance::current().
	 * @return string
	 */
	public static function verdict( array $attention, array $pages, array $status, array $outside = array(), $maintenance = null ) {
		$critical = wp_list_filter( $attention, array( 'severity' => 'critical' ) );
		$warnings = wp_list_filter( $attention, array( 'severity' => 'warning' ) );
		$down     = self::down_from_outside( $pages, $outside );
		$paused   = is_array( $maintenance ) ? self::maintenance_sentence( $maintenance ) : '';
		$said     = array();

		if ( 'confirmed' === $down ) {
			$said[] = self::down_sentence( $outside, $down );
		}

		if ( $critical ) {
			$top      = reset( $critical );
			$sentence = self::headline( $top ) . '.';
			$cause    = HSMON_Admin::started_after( $top );
			if ( '' !== $cause ) {
				$sentence .= ' ' . $cause;
			}
			if ( count( $critical ) > 1 ) {
				/* translators: %s: number of other critical problems. */
				$sentence .= ' ' . sprintf( _n( '%s more critical problem is listed below.', '%s more critical problems are listed below.', count( $critical ) - 1, 'hera-site-monitor' ), number_format_i18n( count( $critical ) - 1 ) );
			}
			$said[] = $sentence;
		}

		// A maintenance page explains a "down" from outside that the site's own check does not confirm.
		if ( '' === $paused && in_array( $down, array( 'outside_only', 'unknown' ), true ) ) {
			$said[] = self::down_sentence( $outside, $down );
		}

		if ( $said ) {
			return trim( implode( ' ', $said ) . ' ' . $paused );
		}

		$none   = self::none_checked( $pages );
		$unseen = self::not_seen( $outside ) ? self::unseen_sentence() : '';

		if ( '' !== $paused ) {
			/* translators: %s: number of problems. */
			return $warnings ? $paused . ' ' . sprintf( _n( '%s problem is worth a look. Nothing critical is open.', '%s problems are worth a look. Nothing critical is open.', count( $warnings ), 'hera-site-monitor' ), number_format_i18n( count( $warnings ) ) ) : $paused;
		}

		if ( $warnings ) {
			/* translators: %s: number of problems. */
			$sentence = sprintf( _n( '%s problem is worth a look. Nothing critical is open.', '%s problems are worth a look. Nothing critical is open.', count( $warnings ), 'hera-site-monitor' ), number_format_i18n( count( $warnings ) ) );
			if ( $none ) {
				$sentence .= ' ' . __( 'No page on the list could be checked at the last check.', 'hera-site-monitor' );
			}
			return trim( $sentence . ' ' . $unseen );
		}

		if ( $none ) {
			return trim( __( 'No page on the list could be checked at the last check, so the page checks cannot tell whether a page is broken. The list below says why. PHP errors are still recorded.', 'hera-site-monitor' ) . ' ' . $unseen );
		}

		if ( '' !== $unseen ) {
			return $unseen;
		}

		if ( HSMON_Page_Check::stalled() ) {
			$due      = HSMON_Page_Check::due_at();
			$sentence = empty( $status['checked_at'] ) || ! $due
				? __( 'The page checks have not run yet: WordPress\'s scheduled tasks (WP-Cron) did not start them. Click Check pages now, and ask your host whether WP-Cron runs on this site. PHP errors are still recorded.', 'hera-site-monitor' )
				/* translators: %s: a span of time, such as "3 hours". */
				: sprintf( __( 'The hourly page check has been due for %s and has not run: WordPress\'s scheduled tasks (WP-Cron) did not start it. Click Check pages now, and ask your host whether WP-Cron runs on this site. PHP errors are still recorded.', 'hera-site-monitor' ), human_time_diff( $due, time() ) );
			if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
				$sentence .= ' ' . __( 'WP-Cron is switched off in wp-config.php, so the checks run only when a task on the server runs WordPress\'s scheduled tasks.', 'hera-site-monitor' );
			}
			return $sentence;
		}

		if ( empty( $status['checked_at'] ) ) {
			return __( 'All clear so far. PHP errors are recorded as they happen, and the pages get their first check a few minutes after activation.', 'hera-site-monitor' );
		}

		$passed    = count( wp_list_filter( $pages, array( 'state' => 'ok' ) ) );
		$unchecked = count( wp_list_filter( $pages, array( 'state' => 'unchecked' ) ) );
		$ago       = HSMON_Admin::time_ago( gmdate( 'Y-m-d H:i:s', (int) $status['checked_at'] ) );

		if ( $unchecked ) {
			/* translators: 1: number of pages that passed, 2: number of pages that could not be checked, 3: how long ago, such as "5 mins ago". */
			return sprintf( _n( 'All clear. No open problems: %1$s page passed its check %3$s, and %2$s could not be checked.', 'All clear. No open problems: %1$s pages passed their check %3$s, and %2$s could not be checked.', $passed, 'hera-site-monitor' ), number_format_i18n( $passed ), number_format_i18n( $unchecked ), $ago );
		}

		/* translators: 1: number of pages, 2: how long ago, such as "5 mins ago". */
		return sprintf( _n( 'All clear. No open problems, and the %1$s page on the list passed its check %2$s.', 'All clear. No open problems, and the %1$s pages on the list passed their check %2$s.', $passed, 'hera-site-monitor' ), number_format_i18n( $passed ), $ago );
	}

	/**
	 * A problem in a few words, naming what it happened in, such as
	 * "Fatal error in Example Contact Form" or "/contact/ looks broken".
	 *
	 * @param array $event Event row.
	 * @return string
	 */
	public static function headline( array $event ) {
		$details = json_decode( (string) $event['details'], true );
		$kind    = is_array( $details ) && isset( $details['kind'] ) ? $details['kind'] : '';
		$name    = self::source_name( (string) $event['source'] );

		switch ( $event['type'] ) {
			case 'php_error':
				$limit = is_array( $details ) && isset( $details['limit'] ) ? $details['limit'] : '';
				if ( 'memory' === $limit ) {
					return __( 'The site ran out of memory', 'hera-site-monitor' );
				}
				if ( 'time' === $limit ) {
					return __( 'A request ran out of time', 'hera-site-monitor' );
				}
				/* translators: %s: plugin, theme or other code the error happened in. */
				return 'fatal' === $kind ? sprintf( __( 'Fatal error in %s', 'hera-site-monitor' ), $name ) : sprintf( __( 'PHP warning in %s', 'hera-site-monitor' ), $name );
			case 'page_check':
				if ( 'critical' === $event['severity'] ) {
					/* translators: %s: path of a page, such as /contact/. */
					return sprintf( __( '%s looks broken', 'hera-site-monitor' ), $name );
				}
				if ( in_array( $kind, HSMON_Page_Check::UNCHECKED_KINDS, true ) ) {
					/* translators: %s: path of a page, such as /members/. */
					return sprintf( __( '%s could not be checked', 'hera-site-monitor' ), $name );
				}
				// The kind in the title, so the list can be read without opening each problem's details.
				/* translators: 1: path of a page, such as /gallery/, 2: what was found, such as Script missing. */
				return sprintf( __( '%1$s: %2$s', 'hera-site-monitor' ), $name, self::finding_label( $kind, 0 ) );
			case 'mail_failed':
				return __( 'An email could not be sent', 'hera-site-monitor' );
			case 'store':
				if ( 'failed_orders' === $kind ) {
					return __( 'Failed orders are piling up', 'hera-site-monitor' );
				}
				if ( 'no_orders' === $kind ) {
					return __( 'Orders stopped coming in', 'hera-site-monitor' );
				}
				return __( 'Problem in the store', 'hera-site-monitor' );
			default:
				return wp_strip_all_tags( (string) $event['summary'] );
		}
	}

	/**
	 * The name of what a problem came from, without its kind: the plugin or
	 * theme name, the page path, or "WordPress core".
	 *
	 * @param string $source Stored source, such as plugin:akismet.
	 * @return string
	 */
	public static function source_name( $source ) {
		$label = HSMON_Admin::source_label( $source );
		$parts = explode( ':', $source, 2 );

		if ( in_array( $parts[0], array( 'plugin', 'theme', 'mu-plugin', 'page' ), true ) ) {
			// The label is "Plugin: Name"; the name follows the first ": ".
			$at = strpos( $label, ': ' );
			return false === $at ? $label : substr( $label, $at + 2 );
		}

		return $label;
	}

	/**
	 * A problem as the screen shows it: what, where, since when, why it matters
	 * and what to do.
	 *
	 * @param array $event Event row.
	 * @return array<string, mixed>
	 */
	public static function problem( array $event ) {
		$details  = json_decode( (string) $event['details'], true );
		$details  = is_array( $details ) ? $details : array();
		$parts    = explode( ':', (string) $event['source'], 2 );
		$fatal    = 'php_error' === $event['type'] && isset( $details['kind'] ) && 'fatal' === $details['kind'];
		$first    = strtotime( $event['first_seen'] . ' UTC' );
		$severity = in_array( $event['severity'], HSMON_Events::SEVERITIES, true ) ? $event['severity'] : 'notice';
		$location = HSMON_Admin::location( $event );

		if ( null !== $event['resolved_at'] ) {
			$badge = 'fixed';
			/* translators: %s: how long ago, such as "5 mins ago". */
			$state = sprintf( __( 'Fixed %s', 'hera-site-monitor' ), HSMON_Admin::time_ago( $event['resolved_at'] ) );
		} elseif ( null !== $event['ignored_at'] && (int) $event['occurrences'] >= (int) $event['ignored_count'] + max( 10, (int) $event['ignored_count'] ) ) {
			$badge = 'worse';
			$state = __( 'Got worse while ignored', 'hera-site-monitor' );
		} elseif ( null !== $event['ignored_at'] ) {
			$badge = 'ignored';
			/* translators: %s: how long ago, such as "5 mins ago". */
			$state = sprintf( __( 'Ignored %s', 'hera-site-monitor' ), HSMON_Admin::time_ago( $event['ignored_at'] ) );
		} elseif ( ! HSMON_Events::is_current( $event ) ) {
			$badge = 'quiet';
			$state = __( 'Not seen for 7 days', 'hera-site-monitor' );
		} elseif ( null !== $event['reopened_at'] ) {
			$badge = 'back';
			$state = __( 'Back again', 'hera-site-monitor' );
		} elseif ( $first && $first >= time() - DAY_IN_SECONDS ) {
			$badge = 'new';
			$state = __( 'New', 'hera-site-monitor' );
		} else {
			$badge = 'ongoing';
			$state = __( 'Ongoing', 'hera-site-monitor' );
		}

		$why  = '';
		$how  = '';
		$help = array();
		if ( $fatal ) {
			$why   = self::fatal_why( isset( $details['context'] ) ? (string) $details['context'] : '' );
			$limit = isset( $details['limit'] ) ? (string) $details['limit'] : '';
			if ( 'memory' === $limit ) {
				$how = __( 'PHP stopped the request when it used all the memory it may use. The code named here is only where it stopped, not necessarily the code at fault. If it started after an update, look at that change first. Otherwise ask your host to raise PHP\'s memory limit, or raise WP_MEMORY_LIMIT in wp-config.php.', 'hera-site-monitor' );
			} elseif ( 'time' === $limit ) {
				$how = __( 'PHP stopped the request when it ran longer than it may. The code named here is only where it stopped, not necessarily the code at fault: a slow outside service, a large import or a loop can cause it. If it started after an update, look at that change first. Otherwise ask your host about PHP\'s time limit, max_execution_time.', 'hera-site-monitor' );
			} else {
				$how = __( 'If it started after an update, go back to the previous version or update again when a fix comes out. Otherwise send this message to the developer of the code named here.', 'hera-site-monitor' );
			}
		} elseif ( 'php_error' === $event['type'] ) {
			$why = __( 'A warning does not stop the page, but it often points to a bug that can get worse after the next update.', 'hera-site-monitor' );
			$how = __( 'Send this message to the developer of the code named here, or ignore it until it gets worse.', 'hera-site-monitor' );
		} elseif ( 'mail_failed' === $event['type'] ) {
			$how = __( 'Check the settings of the plugin or service that sends this site\'s email, then send a test email.', 'hera-site-monitor' );
		} elseif ( in_array( $event['type'], array( 'page_check', 'store' ), true ) && isset( $details['kind'] ) ) {
			$how  = self::what_to_do( (string) $details['kind'], isset( $details['url'] ) ? (string) $details['url'] : '' );
			$help = 'page_check' === $event['type'] ? self::check_help( (string) $details['kind'] ) : array();
		}

		$open = array();
		if ( 'plugin' === $parts[0] ) {
			$open = array( admin_url( 'plugins.php' ), __( 'Open Plugins', 'hera-site-monitor' ) );
		} elseif ( 'theme' === $parts[0] ) {
			$open = array( admin_url( 'themes.php' ), __( 'Open Themes', 'hera-site-monitor' ) );
		} elseif ( 'page' === $parts[0] && isset( $parts[1] ) ) {
			$open = array( home_url( $parts[1] ), __( 'Open the page', 'hera-site-monitor' ) );
		}

		return array(
			'id'         => (int) $event['id'],
			'severity'   => $severity,
			'title'      => self::headline( $event ),
			'state'      => $state,
			'badge'      => $badge,
			'times'      => (int) $event['occurrences'],
			'first_seen' => HSMON_Admin::time_ago( $event['first_seen'] ),
			'last_seen'  => HSMON_Admin::time_ago( $event['last_seen'] ),
			'source'     => isset( $details['limit'] ) ? sprintf(
				/* translators: %s: where PHP stopped, such as "Plugin: Example Shop" or "WordPress core". */
				__( 'Where PHP stopped: %s', 'hera-site-monitor' ),
				HSMON_Admin::source_label( (string) $event['source'] )
			) : HSMON_Admin::source_label( (string) $event['source'] ),
			'summary'    => (string) $event['summary'],
			'location'   => '' !== $location ? $location : self::landing_line( $details ),
			'cause'      => HSMON_Admin::started_after( $event ),
			'why'        => $why,
			'how'        => $how,
			'help'       => $help,
			'open'       => $open,
			'resolved'   => null !== $event['resolved_at'],
			'ignored'    => null !== $event['ignored_at'],
			'quiet'      => 'quiet' === $badge,
		);
	}

	/**
	 * Why a fatal error matters, for the kind of request it stopped.
	 *
	 * @param string $context front, admin, ajax, rest, cron or cli.
	 * @return string
	 */
	public static function fatal_why( $context ) {
		switch ( $context ) {
			case 'admin':
				return __( 'A fatal error stops the request it happens on: this one stopped a screen in wp-admin, which showed "There has been a critical error on this website" or a blank page.', 'hera-site-monitor' );
			case 'ajax':
			case 'rest':
				return __( 'A fatal error stops the request it happens on: this one stopped a background request, so a button, form, block or app that relies on it may not work.', 'hera-site-monitor' );
			case 'cron':
				return __( 'A fatal error stops the request it happens on: this one stopped a scheduled task, so what it does, such as sending emails or publishing posts, may not happen.', 'hera-site-monitor' );
			case 'cli':
				return __( 'A fatal error stops the request it happens on: this one stopped a WP-CLI command.', 'hera-site-monitor' );
			default:
				return __( 'A fatal error stops the page it happens on. Visitors see "There has been a critical error on this website" or a blank page.', 'hera-site-monitor' );
		}
	}

	/**
	 * What to do about a problem a page check or the store check found, in a
	 * sentence or two. Every kind a check can record has one.
	 *
	 * @param string $kind Finding kind, such as css_missing.
	 * @param string $url  Address of the page, when the problem is a page's.
	 * @return string
	 */
	public static function what_to_do( $kind, $url = '' ) {
		switch ( $kind ) {
			case 'critical_error':
			case 'blank':
				return __( 'Open the page to see what visitors see. If a change is named above, undo it first: go back to the previous version of that plugin or theme. A fatal error on this screen may name the code at fault.', 'hera-site-monitor' );
			case 'server_error':
				return __( 'Open the page to see what visitors see. If a change is named above, undo it first. Otherwise look for a fatal error on this screen, or ask your host for the server\'s error log.', 'hera-site-monitor' );
			case 'db_error':
				return __( 'WordPress cannot reach its database. Ask your host whether the database server is running, and check that the database name, user and password in wp-config.php are still right.', 'hera-site-monitor' );
			case 'maintenance':
				return __( 'If no update is running any more, delete the file named .maintenance in the site\'s main folder, or ask your host to, then run the update again.', 'hera-site-monitor' );
			case 'php_messages':
				return __( 'Ask your host or developer to stop PHP showing errors on the live site, for example with WP_DEBUG_DISPLAY set to false in wp-config.php, and send the message to the developer of the code it names.', 'hera-site-monitor' );
			case 'redirect_loop':
				return __( 'Check your redirection, SSL and cache plugins, and that the WordPress Address and Site Address under Settings > General are right.', 'hera-site-monitor' );
			case 'not_found':
				return __( 'If the page moved, take it off the list under Settings and add its new address. If it should still be there, check that it is published.', 'hera-site-monitor' );
			case 'css_missing':
			case 'css_blocked':
			case 'js_missing':
			case 'js_blocked':
				return __( 'Clear the cache of any caching or optimisation plugin, then click Check pages now. If a change is named above, update or reinstall that plugin or theme.', 'hera-site-monitor' );
			case 'unstyled':
				return __( 'Clear the cache of any caching or optimisation plugin, then click Check pages now. If a change is named above, update or reinstall that plugin or theme. If the page now carries its styles inside it on purpose, click Mark as fixed: the next check takes the page as it is now.', 'hera-site-monitor' );
			case 'mixed_content':
				return __( 'Load those files over https://: change their addresses in the theme, page builder or plugin that adds them.', 'hera-site-monitor' );
			case 'shrunk':
				return __( 'Open the page and compare it with what it should show. If part of it is missing, undo a change named above, or restore the page from its revisions or a backup. If the page is meant to be shorter now, click Mark as fixed: the next check takes the page as it is now.', 'hera-site-monitor' );
			case 'cart_missing':
				return __( 'Edit the cart page and add back WooCommerce\'s Cart block, or the [woocommerce_cart] shortcode if the page is built with shortcodes.', 'hera-site-monitor' );
			case 'unreachable':
				return __( 'The site could not load its own page. Ask your host whether the server may send requests to itself, which Tools > Site Health also tests, or allow them in your firewall or security plugin. Until then this page is not checked.', 'hera-site-monitor' );
			case 'blocked':
				return __( 'Allow requests from your server to itself in your firewall or security plugin, or take this page off the list if it needs a password. Until then this page is not checked.', 'hera-site-monitor' );
			case 'challenge':
				return __( 'Let requests from your own server through the security service that answered, such as Cloudflare, or take this page off the list. Until then this page is not checked.', 'hera-site-monitor' );
			case 'unexpected':
				return __( 'A firewall or a security rule may refuse the check. Allow requests from your server to itself in your firewall or security plugin, or ask your host. Until then this page is not checked.', 'hera-site-monitor' );
			case 'redirected':
				if ( '' !== $url && function_exists( 'wc_get_checkout_url' ) && HSMON_Page_Check::same_address( $url, wc_get_checkout_url() ) ) {
					return __( 'Take the checkout off the list under Settings: the check has no cart, so it can never see the checkout, and the cart page is checked already.', 'hera-site-monitor' );
				}
				return __( 'If the page moved, take it off the list under Settings and add the address it now sends visitors to.', 'hera-site-monitor' );
			case 'password':
				return __( 'A page behind a password cannot be checked. Take it off the list under Settings, or check it yourself after a change.', 'hera-site-monitor' );
			case 'maintenance_mode':
				return __( 'Nothing to do while the site is meant to be closed. If it should be open, turn off maintenance or coming soon mode in the plugin that turned it on.', 'hera-site-monitor' );
			case 'failed_orders':
				return __( 'Open WooCommerce > Orders, show the failed orders and read their notes, then check your payment provider\'s dashboard.', 'hera-site-monitor' );
			case 'no_orders':
				return __( 'Place a test order to see whether the checkout and the payment methods work, and look for errors in your payment provider\'s dashboard.', 'hera-site-monitor' );
			default:
				return '';
		}
	}

	/**
	 * Where the home page was checked, when it sends visitors to another page
	 * of the site.
	 *
	 * @param array $details A page result, or a page problem's details.
	 * @return string
	 */
	public static function landing_line( array $details ) {
		/* translators: %s: address of a page of this site, such as /en/. */
		return empty( $details['landing'] ) ? '' : sprintf( __( 'Checked at %s, where the home page sends visitors.', 'hera-site-monitor' ), (string) $details['landing'] );
	}

	/**
	 * The pages on the list now, with their last result, history and load time.
	 *
	 * @param array $status Stored page check status.
	 * @return array[]
	 */
	public static function page_rows( array $status ) {
		$words = array(
			'ok'        => __( 'OK', 'hera-site-monitor' ),
			'problem'   => __( 'Problem found', 'hera-site-monitor' ),
			'broken'    => __( 'Broken', 'hera-site-monitor' ),
			'unchecked' => __( 'Could not check', 'hera-site-monitor' ),
			'pending'   => __( 'Not checked yet', 'hera-site-monitor' ),
		);

		$rows = array();
		foreach ( HSMON_Page_Check::pages() as $url ) {
			$result = isset( $status['pages'][ $url ] ) ? $status['pages'][ $url ] : null;
			$label  = '';
			if ( null === $result ) {
				$state   = 'pending';
				$details = __( 'Waiting for its first check.', 'hera-site-monitor' );
			} else {
				$state = isset( $result['state'] ) && isset( $words[ $result['state'] ] ) ? $result['state'] : 'unchecked';
				if ( 'problem' === $state && isset( $result['severity'] ) && 'critical' === $result['severity'] ) {
					$state = 'broken';
				}
				if ( 'unchecked' === $state ) {
					$details = trim( implode( ' ', (array) ( isset( $result['findings'] ) ? $result['findings'] : array() ) ) . ' ' . __( 'This is not a problem with the page itself.', 'hera-site-monitor' ) );
				} elseif ( empty( $result['findings'] ) ) {
					$details = __( 'No problem found.', 'hera-site-monitor' );
				} else {
					$details = implode( ' ', (array) $result['findings'] );
				}
				$kinds = isset( $result['kinds'] ) ? array_values( (array) $result['kinds'] ) : array();
				if ( 'ok' !== $state && $kinds ) {
					$label = self::finding_label( $kinds[0], isset( $result['code'] ) ? (int) $result['code'] : 0 );
					if ( count( $kinds ) > 1 ) {
						/* translators: 1: a finding in a few words, 2: number of other findings. */
						$label = sprintf( __( '%1$s +%2$s', 'hera-site-monitor' ), $label, number_format_i18n( count( $kinds ) - 1 ) );
					}
				}
			}

			$rows[] = array(
				'url'      => $url,
				'path'     => substr( HSMON_Page_Check::source( $url ), 5 ),
				'state'    => $state,
				'word'     => $words[ $state ],
				'history'  => HSMON_Page_Check::history( $url ),
				'ms'       => null !== $result && ! empty( $result['ms'] ) ? (int) $result['ms'] : 0,
				'times'    => HSMON_Page_Check::times( $url ),
				'code'     => null !== $result && isset( $result['code'] ) ? (int) $result['code'] : 0,
				'findings' => null !== $result && 'ok' !== $state ? array_values( (array) ( isset( $result['findings'] ) ? $result['findings'] : array() ) ) : array(),
				'label'    => $label,
				'details'  => $details,
				'found'    => null !== $result && 'ok' !== $state ? self::found( $result ) : array(),
				'kinds'    => null !== $result && isset( $result['kinds'] ) ? array_values( (array) $result['kinds'] ) : array(),
				'landing'  => null !== $result ? self::landing_line( $result ) : '',
			);
		}

		return $rows;
	}

	/**
	 * What a page check found, one short line each: a name and what it means.
	 *
	 * @param array $result Stored result of one page.
	 * @return array[] Each: label, text.
	 */
	private static function found( array $result ) {
		$code  = isset( $result['code'] ) ? (int) $result['code'] : 0;
		$items = isset( $result['found'] ) ? (array) $result['found'] : array_map(
			function ( $kind ) {
				return array(
					'kind'    => $kind,
					'subject' => '',
				);
			},
			isset( $result['kinds'] ) ? (array) $result['kinds'] : array()
		);
		$lines = array();
		foreach ( $items as $item ) {
			$lines[] = array(
				'label' => self::finding_label( $item['kind'], $code ),
				'text'  => self::finding_short( $item['kind'], (string) $item['subject'], $code ),
				'help'  => self::check_help( $item['kind'] ),
			);
		}

		return $lines;
	}

	/**
	 * What a page check finding means, in one short sentence.
	 *
	 * @param string $kind    Finding kind, such as js_missing.
	 * @param string $subject What it is about, such as a script's path.
	 * @param int    $code    HTTP status of the page.
	 * @return string
	 */
	public static function finding_short( $kind, $subject, $code ) {
		$file = '' === $subject ? '' : wp_basename( (string) wp_parse_url( $subject, PHP_URL_PATH ) );

		switch ( $kind ) {
			case 'server_error':
				/* translators: %d: HTTP status code. */
				return sprintf( __( 'The server answers with error %d instead of the page.', 'hera-site-monitor' ), $code );
			case 'password':
				return __( 'The page asks for a password, so it is not checked.', 'hera-site-monitor' );
			case 'critical_error':
				return __( 'Visitors see "There has been a critical error on this website".', 'hera-site-monitor' );
			case 'db_error':
				return __( 'Visitors see "Error establishing a database connection".', 'hera-site-monitor' );
			case 'maintenance':
				return __( 'Visitors see the maintenance message instead of the page.', 'hera-site-monitor' );
			case 'php_messages':
				return __( 'PHP warnings or notices show in the page, where visitors see them.', 'hera-site-monitor' );
			case 'redirect_loop':
				return __( 'The page redirects in a loop and never loads.', 'hera-site-monitor' );
			case 'blank':
				return __( 'The page loads but shows nothing.', 'hera-site-monitor' );
			case 'not_found':
				return __( 'The address answers "not found". The page may have moved.', 'hera-site-monitor' );
			case 'css_missing':
				/* translators: %s: file name, such as style.css. */
				return '' === $file ? __( 'A stylesheet cannot be loaded, so the page may lose its design.', 'hera-site-monitor' ) : sprintf( __( '%s cannot be loaded, so the page may lose its design.', 'hera-site-monitor' ), $file );
			case 'css_blocked':
				/* translators: %s: file name, such as style.css. */
				return '' === $file ? __( 'Browsers refuse a stylesheet, so the page may lose its design.', 'hera-site-monitor' ) : sprintf( __( 'Browsers refuse %s, so the page may lose its design.', 'hera-site-monitor' ), $file );
			case 'js_missing':
				/* translators: %s: file name, such as slider.js. */
				return '' === $file ? __( 'A script cannot be loaded, so menus, sliders or forms may stop working.', 'hera-site-monitor' ) : sprintf( __( '%s cannot be loaded, so menus, sliders or forms may stop working.', 'hera-site-monitor' ), $file );
			case 'js_blocked':
				/* translators: %s: file name, such as slider.js. */
				return '' === $file ? __( 'Browsers refuse a script, so menus, sliders or forms may stop working.', 'hera-site-monitor' ) : sprintf( __( 'Browsers refuse %s, so menus, sliders or forms may stop working.', 'hera-site-monitor' ), $file );
			case 'mixed_content':
				return __( 'Some files load over insecure http://, and browsers block them.', 'hera-site-monitor' );
			case 'unstyled':
				return __( 'The page no longer loads any stylesheet and shows without its design.', 'hera-site-monitor' );
			case 'shrunk':
				return __( 'The page is much shorter than at the last good check. Part of it may be missing.', 'hera-site-monitor' );
			case 'cart_missing':
				return __( 'The cart page no longer shows the cart.', 'hera-site-monitor' );
			case 'blocked':
				return __( 'The site was refused its own page, often by a firewall or a password. Not a problem with the page.', 'hera-site-monitor' );
			case 'challenge':
				return __( 'A security check answered instead of the page. Not a problem with the page.', 'hera-site-monitor' );
			case 'unreachable':
				return __( 'The site could not reach its own page. Not a problem with the page.', 'hera-site-monitor' );
			case 'redirected':
				/* translators: %s: the address the page sent the check on to, such as /cart/. */
				return '' === $subject ? __( 'The page sent the check on to another address, so it was not checked.', 'hera-site-monitor' ) : sprintf( __( 'The page sent the check on to %s, so it was not checked.', 'hera-site-monitor' ), $subject );
			case 'unexpected':
				/* translators: %d: HTTP status code. */
				return sprintf( __( 'The page answered with HTTP %d instead of the page, so it was not checked.', 'hera-site-monitor' ), $code );
			case 'maintenance_mode':
				return __( 'Visitors see the site\'s maintenance or coming soon page, so the page was not checked.', 'hera-site-monitor' );
			default:
				return __( 'See the problem on the Site Monitor screen for details.', 'hera-site-monitor' );
		}
	}

	/**
	 * A page check finding in a few words, for the Details column.
	 *
	 * @param string $kind Finding kind, such as js_missing.
	 * @param int    $code HTTP status of the page, 0 when it did not answer.
	 * @return string
	 */
	public static function finding_label( $kind, $code ) {
		$labels = array(
			'server_error'     => __( 'Server error', 'hera-site-monitor' ),
			'critical_error'   => __( 'Critical error message', 'hera-site-monitor' ),
			'db_error'         => __( 'Database error', 'hera-site-monitor' ),
			'maintenance'      => __( 'Maintenance message', 'hera-site-monitor' ),
			'php_messages'     => __( 'PHP messages in the page', 'hera-site-monitor' ),
			'redirect_loop'    => __( 'Redirect loop', 'hera-site-monitor' ),
			'blank'            => __( 'Blank page', 'hera-site-monitor' ),
			'not_found'        => __( 'Page not found', 'hera-site-monitor' ),
			'css_missing'      => __( 'Stylesheet missing', 'hera-site-monitor' ),
			'css_blocked'      => __( 'Stylesheet refused', 'hera-site-monitor' ),
			'js_missing'       => __( 'Script missing', 'hera-site-monitor' ),
			'js_blocked'       => __( 'Script refused', 'hera-site-monitor' ),
			'mixed_content'    => __( 'Insecure files', 'hera-site-monitor' ),
			'unstyled'         => __( 'No stylesheet', 'hera-site-monitor' ),
			'shrunk'           => __( 'Much smaller than before', 'hera-site-monitor' ),
			'cart_missing'     => __( 'Cart missing', 'hera-site-monitor' ),
			'blocked'          => __( 'Refused', 'hera-site-monitor' ),
			'challenge'        => __( 'Security challenge', 'hera-site-monitor' ),
			'unreachable'      => __( 'Could not connect', 'hera-site-monitor' ),
			'redirected'       => __( 'Sent elsewhere', 'hera-site-monitor' ),
			'unexpected'       => __( 'Unexpected answer', 'hera-site-monitor' ),
			'maintenance_mode' => __( 'Maintenance mode', 'hera-site-monitor' ),
			'password'         => __( 'Password', 'hera-site-monitor' ),
		);
		$label  = isset( $labels[ $kind ] ) ? $labels[ $kind ] : __( 'Problem found', 'hera-site-monitor' );

		// The status code says the most for these, such as Refused · 403.
		if ( $code >= 100 && in_array( $kind, array( 'server_error', 'not_found', 'blocked', 'unexpected', 'redirected' ), true ) ) {
			/* translators: 1 and 2: two parts joined by a dot, such as "Refused · 403". */
			$label = sprintf( __( '%1$s · %2$s', 'hera-site-monitor' ), $label, $code );
		}

		return $label;
	}

	/**
	 * Where See history goes: the History card of the site's page in the
	 * HeraPress dashboard, as history_url names it, else as the site's page with
	 * #monitor-history, the anchor the hub gives that card. Never another
	 * address built from HeraPress's, so a page that moves breaks no link.
	 *
	 * @param array $monitor The monitor results, from HSMON_Connection::monitor().
	 * @return string Empty when HeraPress sent neither address.
	 */
	public static function history_link( array $monitor ) {
		if ( ! empty( $monitor['history_url'] ) ) {
			return $monitor['history_url'];
		}

		return empty( $monitor['dashboard_url'] ) ? '' : strtok( $monitor['dashboard_url'], '#' ) . '#monitor-history';
	}

	/**
	 * Whether HeraPress says the site is on its free plan, by the plan's code,
	 * which never follows the plan's display name.
	 *
	 * @param array $monitor The monitor results, from HSMON_Connection::monitor().
	 * @return bool
	 */
	public static function free_plan( array $monitor ) {
		return isset( $monitor['plan_code'] ) && 'free' === $monitor['plan_code'];
	}

	/**
	 * What HeraPress tells about a changed page until its owner reviews it:
	 * a further change at most once a day, and a broken look at once,
	 * which a page that already looks broken has had.
	 *
	 * @param array $shot One of the latest screenshots in the monitor results.
	 * @return string Empty for a screenshot that did not change.
	 */
	public static function review_note( array $shot ) {
		if ( 'changed' !== $shot['verdict'] ) {
			return '';
		}
		if ( isset( $shot['change'] ) && 'break' === $shot['change'] ) {
			return __( 'Until you review it, HeraPress tells you about further changes to this page at most once a day.', 'hera-site-monitor' );
		}
		return __( 'Until you review it, HeraPress tells you about further changes to this page at most once a day, and at once if it looks broken.', 'hera-site-monitor' );
	}

	/**
	 * Whether any of the latest screenshots reads as a broken page.
	 *
	 * @param array $latest The latest screenshots, from HSMON_Connection::monitor().
	 * @return bool
	 */
	public static function broken_shots( array $latest ) {
		return (bool) wp_list_filter( $latest, self::BROKEN );
	}

	/**
	 * What a screenshot from HeraPress shows, in words, and the tone of its
	 * label. A picture HeraPress could not compare says what it saw instead,
	 * in a few words for a device tab's chip when $short is true.
	 *
	 * @param array $shot  One of the latest screenshots in the monitor results.
	 * @param bool  $short Whether to name what HeraPress saw in at most about 14 characters.
	 * @return array{0: string, 1: string} Label and tone (ok, warning, critical or off).
	 */
	public static function shot_label( array $shot, $short = false ) {
		switch ( $shot['verdict'] ) {
			case 'baseline':
				return array( __( 'Approved look recorded', 'hera-site-monitor' ), 'ok' );
			case 'changed':
				return isset( $shot['change'] ) && 'break' === $shot['change'] ? array( __( 'Looks broken', 'hera-site-monitor' ), 'critical' ) : array( __( 'Changed, to review', 'hera-site-monitor' ), 'warning' );
			case 'could_not_see':
				break;
			default:
				return array( __( 'Matches the approved look', 'hera-site-monitor' ), 'ok' );
		}

		$reason = isset( $shot['reason'] ) ? (string) $shot['reason'] : '';
		if ( in_array( $reason, array( 'maintenance_page', 'maintenance' ), true ) ) {
			return array( $short ? __( 'Maintenance', 'hera-site-monitor' ) : __( 'Maintenance page', 'hera-site-monitor' ), 'off' );
		}
		if ( 'coming_soon' === $reason ) {
			return array( $short ? __( 'Coming soon', 'hera-site-monitor' ) : __( 'Coming soon page', 'hera-site-monitor' ), 'off' );
		}
		if ( in_array( $reason, array( 'challenge_page', 'cloudflare_challenge', 'rate_limited' ), true ) ) {
			return array( $short ? __( 'Bot check', 'hera-site-monitor' ) : __( 'Blocked by a bot check', 'hera-site-monitor' ), 'off' );
		}
		if ( 'blank_page' === $reason ) {
			return array( __( 'Blank page', 'hera-site-monitor' ), 'warning' );
		}
		$status = preg_match( '/^http_(\d{3})$/', $reason, $match ) ? (int) $match[1] : 0;
		if ( in_array( $reason, array( 'critical_error', 'database_error', 'php_error_shown' ), true ) || $status >= 500 ) {
			return array( __( 'Error page', 'hera-site-monitor' ), 'warning' );
		}
		if ( $status ) {
			return array(
				$short
					/* translators: %d: HTTP status code. */
					? sprintf( __( 'HTTP %d', 'hera-site-monitor' ), $status )
					/* translators: %d: HTTP status code, such as 404. */
					: sprintf( __( 'The page answered HTTP %d', 'hera-site-monitor' ), $status ),
				'warning',
			);
		}

		return array( $short ? __( 'Not seen', 'hera-site-monitor' ) : __( 'Could not be seen', 'hera-site-monitor' ), 'off' );
	}

	/**
	 * The changes of the last days, newest first, each with the problems that
	 * first appeared within the hour after it.
	 *
	 * @param array[] $events Open and recently fixed problems.
	 * @param int     $days   How many days back; 0 for the whole change log.
	 * @return array[] Each: change, when (Unix time), text, problems (event rows).
	 */
	public static function timeline( array $events, $days = 7 ) {
		$since   = $days > 0 ? time() - $days * DAY_IN_SECONDS : 0;
		$entries = array();

		foreach ( HSMON_Changes::recent( HSMON_Changes::LOG_SIZE ) as $change ) {
			if ( (int) $change['time'] < $since ) {
				continue;
			}
			$entries[] = array(
				'change'   => $change,
				'when'     => (int) $change['time'],
				'text'     => HSMON_Changes::describe( $change ),
				'problems' => array(),
			);
		}

		foreach ( $events as $event ) {
			$before = HSMON_Changes::before( $event['first_seen'] );
			if ( empty( $before ) ) {
				continue;
			}
			foreach ( $entries as $i => $entry ) {
				if ( $entry['change'] === $before[0] ) {
					$entries[ $i ]['problems'][ (int) $event['id'] ] = $event;
					break;
				}
			}
		}

		return $entries;
	}

	/**
	 * The tiles: one per thing Hera Site Monitor watches, and one for what only
	 * an outside check can see. Each says one figure and one short line.
	 *
	 * @param array[]    $attention   Open problems.
	 * @param array[]    $pages       Page rows.
	 * @param array[]    $timeline    Timeline entries.
	 * @param array|null $maintenance From HSMON_Maintenance::current().
	 * @return array[] Each: key, title, state (critical, warning, ok, off, neutral), value, note, bars, link, extra.
	 */
	public static function tiles( array $attention, array $pages, array $timeline, $maintenance = null ) {
		$tiles = array();

		// PHP fatal errors, with whether those raised while earlier plugins load are seen.
		$this_week = HSMON_Stats::week( 'php_fatal' );
		$last_week = HSMON_Stats::week( 'php_fatal', true );
		if ( 0 === $this_week && 0 === $last_week ) {
			$note = __( 'None last week either', 'hera-site-monitor' );
		} elseif ( $this_week > $last_week ) {
			/* translators: %s: a number. */
			$note = sprintf( __( 'This week, %s more than last week', 'hera-site-monitor' ), number_format_i18n( $this_week - $last_week ) );
		} elseif ( $this_week < $last_week ) {
			/* translators: %s: a number. */
			$note = sprintf( __( 'This week, %s fewer than last week', 'hera-site-monitor' ), number_format_i18n( $last_week - $this_week ) );
		} else {
			$note = __( 'This week, as many as last week', 'hera-site-monitor' );
		}
		$early   = HSMON_Early::enabled();
		$working = $early && HSMON_Early::is_installed();
		$tiles[] = array(
			'key'   => 'php',
			'title' => __( 'PHP errors', 'hera-site-monitor' ),
			// Only fatal errors: a warning row, if the table holds one, stays in the list but not in this tile.
			'state' => self::worst(
				wp_list_filter(
					$attention,
					array(
						'type'     => 'php_error',
						'severity' => 'critical',
					)
				)
			),
			'value' => $this_week
				/* translators: %s: number of fatal errors. */
				? sprintf( _n( '%s fatal error', '%s fatal errors', $this_week, 'hera-site-monitor' ), number_format_i18n( $this_week ) )
				: __( 'None this week', 'hera-site-monitor' ),
			'note'  => $note,
			'bars'  => HSMON_Stats::series( 'php_fatal', 7 ),
			'link'  => '',
			'extra' => array(
				$working ? __( 'Early errors: on', 'hera-site-monitor' ) : ( $early ? __( 'Early errors: not working', 'hera-site-monitor' ) : __( 'Early errors: off', 'hera-site-monitor' ) ),
				$working ? '' : array( admin_url( 'admin.php?page=' . HSMON_Admin::SETTINGS_PAGE ), $early ? __( 'See why', 'hera-site-monitor' ) : __( 'Turn on', 'hera-site-monitor' ) ),
			),
		);

		// Pages. Before the first check there is no state to show.
		$checked = wp_list_filter( $pages, array( 'state' => 'pending' ), 'NOT' );
		$checks  = HSMON_Stats::week( 'checks' );
		$tile    = array(
			'key'   => 'pages',
			'title' => __( 'Pages', 'hera-site-monitor' ),
			'state' => $checked ? self::worst( wp_list_filter( $attention, array( 'type' => 'page_check' ) ) ) : 'neutral',
			/* translators: 1: pages that passed, 2: pages checked. */
			'value' => $checked ? sprintf( __( '%1$s of %2$s OK', 'hera-site-monitor' ), number_format_i18n( count( wp_list_filter( $pages, array( 'state' => 'ok' ) ) ) ), number_format_i18n( count( $checked ) ) ) : __( 'Not checked yet', 'hera-site-monitor' ),
			/* translators: %s: number of page checks. */
			'note'  => sprintf( _n( '%s check this week', '%s checks this week', $checks, 'hera-site-monitor' ), number_format_i18n( $checks ) ),
			'bars'  => array(),
			'link'  => array( admin_url( 'admin.php?page=' . HSMON_Admin::PAGES_PAGE ), __( 'View page checks', 'hera-site-monitor' ) ),
			'extra' => array(),
		);
		// A page that could not be checked is not OK either.
		if ( 'ok' === $tile['state'] && wp_list_filter( $checked, array( 'state' => 'unchecked' ) ) ) {
			$tile['state'] = self::none_checked( $pages ) && ! is_array( $maintenance ) ? 'warning' : 'notice';
			$tile['word']  = __( 'Could not check', 'hera-site-monitor' );
		}
		if ( ! (array) get_option( HSMON_Page_Check::PAGES_OPTION, array() ) ) {
			$tile['extra'] = array(
				count( HSMON_Page_Check::pages() ) > 1 ? __( 'Only the home page and the cart are checked', 'hera-site-monitor' ) : __( 'Only the home page is checked', 'hera-site-monitor' ),
				array( admin_url( 'admin.php?page=' . HSMON_Admin::SETTINGS_PAGE ), __( 'Choose pages', 'hera-site-monitor' ) ),
			);
		}
		$tiles[] = $tile;

		// Updates and changes.
		$followed = count(
			array_filter(
				$timeline,
				function ( $entry ) {
					return ! empty( $entry['problems'] );
				}
			)
		);
		$tiles[]  = array(
			'key'   => 'changes',
			'title' => __( 'Updates and changes', 'hera-site-monitor' ),
			'state' => 'neutral',
			/* translators: %s: number of changes or orders. */
			'value' => sprintf( _n( '%s this week', '%s this week', count( $timeline ), 'hera-site-monitor' ), number_format_i18n( count( $timeline ) ) ),
			/* translators: %s: number of changes. */
			'note'  => $followed ? sprintf( _n( '%s followed by a problem', '%s followed by a problem', $followed, 'hera-site-monitor' ), number_format_i18n( $followed ) ) : __( 'None followed by a problem', 'hera-site-monitor' ),
			'bars'  => array(),
			'link'  => array( admin_url( 'admin.php?page=' . HSMON_Admin::CHANGES_PAGE ), __( 'View changes', 'hera-site-monitor' ) ),
			'extra' => array(),
		);

		// Store orders.
		if ( class_exists( 'HSMON_WooCommerce' ) ) {
			$failed  = count(
				array_filter(
					array_map( 'intval', (array) get_option( HSMON_WooCommerce::FAILED_OPTION, array() ) ),
					function ( $time ) {
						return $time >= time() - DAY_IN_SECONDS;
					}
				)
			);
			$orders  = HSMON_WooCommerce::count_orders( time() - 7 * DAY_IN_SECONDS, time() );
			$tiles[] = array(
				'key'   => 'store',
				'title' => __( 'Store orders', 'hera-site-monitor' ),
				'state' => self::worst( wp_list_filter( $attention, array( 'type' => 'store' ) ) ),
				/* translators: %s: number of changes or orders. */
				'value' => sprintf( _n( '%s this week', '%s this week', $orders, 'hera-site-monitor' ), number_format_i18n( $orders ) ),
				/* translators: %s: number of failed orders. */
				'note'  => $failed ? sprintf( _n( '%s failed in the last 24 hours', '%s failed in the last 24 hours', $failed, 'hera-site-monitor' ), number_format_i18n( $failed ) ) : __( 'None failed in the last 24 hours', 'hera-site-monitor' ),
				'bars'  => array(),
				'link'  => '',
				'extra' => array(),
			);
		}

		// Email.
		$sent    = HSMON_Stats::week( 'mail_sent' );
		$bounced = HSMON_Stats::week( 'mail_failed' );
		$tiles[] = array(
			'key'   => 'email',
			'title' => __( 'Email', 'hera-site-monitor' ),
			'state' => self::worst( wp_list_filter( $attention, array( 'type' => 'mail_failed' ) ) ),
			/* translators: %s: number of emails. */
			'value' => sprintf( _n( '%s sent this week', '%s sent this week', $sent, 'hera-site-monitor' ), number_format_i18n( $sent ) ),
			/* translators: %s: number of emails. */
			'note'  => $bounced ? sprintf( _n( '%s could not be sent', '%s could not be sent', $bounced, 'hera-site-monitor' ), number_format_i18n( $bounced ) ) : __( 'None failed', 'hera-site-monitor' ),
			'bars'  => array(),
			'link'  => '',
			'extra' => array(),
		);

		// What only an outside check can see; the HeraPress card below explains it.
		$tiles[] = self::outside_tile();

		return $tiles;
	}

	/**
	 * The tile for what HeraPress sees from outside: whether the site is up,
	 * its last 7 days, and a line on its screenshots that leads to their
	 * card, once the site is connected.
	 *
	 * @return array
	 */
	private static function outside_tile() {
		$tile = array(
			'key'   => 'outside',
			'title' => __( 'From outside', 'hera-site-monitor' ),
			'state' => 'neutral',
			'value' => __( 'Watched by HeraPress', 'hera-site-monitor' ),
			'note'  => '',
			'bars'  => array(),
			'link'  => array(),
			'extra' => array(),
		);

		if ( ! HSMON_Connection::is_connected() ) {
			$tile['state'] = 'off';
			$tile['value'] = __( 'Not connected', 'hera-site-monitor' );
			// Only the card's own button connects; a second "Connect" here only scrolled to it.
			$tile['link'] = array( '#hsmon-hub', __( 'Learn more', 'hera-site-monitor' ) );
			return $tile;
		}

		if ( HSMON_Connection::moved() ) {
			$tile['state'] = 'warning';
			$tile['word']  = __( 'Copy', 'hera-site-monitor' );
			$tile['value'] = __( 'Copy of another site', 'hera-site-monitor' );
			$tile['note']  = __( 'This copy sends HeraPress nothing. The HeraPress card says why.', 'hera-site-monitor' );
			$tile['link']  = array( '#hsmon-hub', __( 'Learn more', 'hera-site-monitor' ) );
			return $tile;
		}

		$monitor      = HSMON_Connection::monitor();
		$open         = array( HSMON_Connection::dashboard_url(), __( 'Open in HeraPress', 'hera-site-monitor' ) );
		$tile['link'] = $open;
		if ( HSMON_Connection::is_local() ) {
			// HeraPress sends a local site's alerts but never checks it from outside.
			$tile['value'] = __( 'Alerts only', 'hera-site-monitor' );
			$tile['note']  = __( 'Local sites are not checked from outside.', 'hera-site-monitor' );
			return $tile;
		}
		if ( null === $monitor ) {
			$tile['note'] = __( 'The first results arrive within 15 minutes.', 'hera-site-monitor' );
			return $tile;
		}

		$up   = $monitor['uptime'];
		$days = (int) $monitor['history_days'];
		if ( 'down' === $up['state'] ) {
			$tile['state'] = 'critical';
			$tile['word']  = __( 'Down', 'hera-site-monitor' );
			/* translators: %s: when, such as "Today, 9:12 am". */
			$tile['value'] = $up['since'] ? sprintf( __( 'Down since %s', 'hera-site-monitor' ), self::when( $up['since'] ) ) : __( 'Down', 'hera-site-monitor' );
			$tile['note']  = __( 'Confirmed by a second check from outside.', 'hera-site-monitor' );
		} elseif ( 'up' === $up['state'] ) {
			$tile['state'] = 'ok';
			$tile['word']  = __( 'Up', 'hera-site-monitor' );
			/* translators: %s: a percentage, such as 99.98. */
			$tile['value'] = null === $up['percent'] ? __( 'Up', 'hera-site-monitor' ) : sprintf( __( '%s%% up', 'hera-site-monitor' ), number_format_i18n( $up['percent'], 2 ) );
			// Over the history the site's plan keeps (plan.history_days), as HeraPress counts them.
			/* translators: %s: number of days. */
			$span         = sprintf( _n( 'Last %s day', 'Last %s days', $days, 'hera-site-monitor' ), number_format_i18n( $days ) );
			$tile['note'] = $up['incidents']
				/* translators: 1: a span of days, such as "Last 7 days", 2: number of outages, 3: how long the site was down, such as "2 mins". */
				? sprintf( _n( '%1$s, %2$s outage, %3$s down', '%1$s, %2$s outages, %3$s down', $up['incidents'], 'hera-site-monitor' ), $span, number_format_i18n( $up['incidents'] ), human_time_diff( 0, max( 60, $up['down_seconds'] ) ) )
				/* translators: %s: a span of days, such as "Last 7 days". */
				: sprintf( __( '%s, no outage', 'hera-site-monitor' ), $span );
		} elseif ( 'maintenance' === $up['state'] ) {
			$tile['state'] = 'notice';
			$tile['word']  = __( 'Maintenance', 'hera-site-monitor' );
			$tile['value'] = __( 'Maintenance page', 'hera-site-monitor' );
			$tile['note']  = __( 'Visitors see a maintenance or coming soon page. It does not count as downtime.', 'hera-site-monitor' );
		} elseif ( 'could_not_see' === $up['state'] ) {
			$tile['state'] = 'warning';
			$tile['word']  = __( 'Could not see', 'hera-site-monitor' );
			$tile['value'] = __( 'Could not see the site', 'hera-site-monitor' );
			$tile['note']  = __( 'A bot check or a firewall answered instead.', 'hera-site-monitor' );
			$tile['link']  = self::outside_help();
		} else {
			$tile['value'] = __( 'Waiting for the first check', 'hera-site-monitor' );
		}

		$fresh = HSMON_Connection::freshness();
		if ( null !== $up && ! $fresh['current'] ) {
			$seen          = HSMON_Admin::time_ago( gmdate( 'Y-m-d H:i:s', $up['checked_at'] ? $up['checked_at'] : $fresh['since'] ) );
			$tile['state'] = 'stale';
			$tile['word']  = __( 'Not current', 'hera-site-monitor' );
			$tile['link']  = $open;
			if ( 'up' === $up['state'] ) {
				/* translators: %s: how long ago, such as "3 hours ago". */
				$tile['value'] = sprintf( __( 'Last seen up %s', 'hera-site-monitor' ), $seen );
			} elseif ( 'down' === $up['state'] ) {
				/* translators: %s: how long ago, such as "3 hours ago". */
				$tile['value'] = sprintf( __( 'Last seen down %s', 'hera-site-monitor' ), $seen );
			} else {
				/* translators: %s: how long ago, such as "3 hours ago". */
				$tile['value'] = sprintf( __( 'Last checked %s', 'hera-site-monitor' ), $seen );
			}
			$tile['note'] = self::stale_note( $fresh );
		}

		// The Screenshots card under the tiles shows them.
		$shots  = $monitor['screenshots'];
		$unseen = $shots ? wp_list_filter( $shots['latest'], array( 'verdict' => 'could_not_see' ) ) : array();
		$card   = array( '#hsmon-shots', __( 'See screenshots', 'hera-site-monitor' ) );
		if ( null === $shots || ! $shots['latest'] ) {
			$tile['extra'] = array( __( 'Screenshots: none yet', 'hera-site-monitor' ), $card );
		} elseif ( self::broken_shots( $shots['latest'] ) ) {
			// With the label of the Screenshots card, so a broken look does not read as fine under a green Up.
			$tile['extra'] = array( __( 'Screenshots:', 'hera-site-monitor' ), $card, array( __( 'Looks broken', 'hera-site-monitor' ), 'critical' ) );
		} elseif ( $shots['to_review'] ) {
			$tile['extra'] = array(
				/* translators: %s: number of screenshots. */
				sprintf( _n( 'Screenshots: %s change to review', 'Screenshots: %s changes to review', $shots['to_review'], 'hera-site-monitor' ), number_format_i18n( $shots['to_review'] ) ),
				$card,
			);
		} elseif ( $unseen ) {
			/* translators: %s: what HeraPress saw instead of the page, such as Maintenance page. */
			$tile['extra'] = array( sprintf( __( 'Screenshots: %s', 'hera-site-monitor' ), self::shot_label( reset( $unseen ) )[0] ), $card );
		} else {
			$tile['extra'] = array( __( 'Screenshots: match the approved look', 'hera-site-monitor' ), $card );
		}

		return $tile;
	}

	/**
	 * Why HeraPress's copy is not current, in one sentence.
	 *
	 * @param array $fresh From HSMON_Connection::freshness().
	 * @return string Empty when it is current.
	 */
	public static function stale_note( array $fresh ) {
		if ( $fresh['current'] ) {
			return '';
		}
		$when = self::when( $fresh['since'] );

		switch ( $fresh['reason'] ) {
			case 'no_answer':
				/* translators: %s: when, such as "Today, 4:58 pm". */
				return sprintf( __( 'HeraPress has not answered since %s.', 'hera-site-monitor' ), $when );
			case 'not_checked':
				/* translators: %s: when, such as "Today, 4:58 pm". */
				return sprintf( __( 'HeraPress has not checked the site from outside since %s.', 'hera-site-monitor' ), $when );
			default:
				/* translators: %s: when, such as "Today, 4:58 pm". */
				return sprintf( __( 'No contact with HeraPress since %s.', 'hera-site-monitor' ), $when );
		}
	}

	/**
	 * When something happened, in the site's time: "Today, 4:33 am",
	 * "Yesterday, 3:30 pm" or the date and time.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function when( $time ) {
		/* translators: 1: a day, such as Today, 2: a time of day. */
		return sprintf( __( '%1$s, %2$s', 'hera-site-monitor' ), self::day( $time ), wp_date( get_option( 'time_format' ), $time ) );
	}

	/**
	 * The day of a time, in the site's time zone: Today, Yesterday or the date.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function day( $time ) {
		$day = wp_date( 'Y-m-d', $time );
		if ( wp_date( 'Y-m-d' ) === $day ) {
			return __( 'Today', 'hera-site-monitor' );
		}
		if ( wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) === $day ) {
			return __( 'Yesterday', 'hera-site-monitor' );
		}

		return wp_date( get_option( 'date_format' ), $time );
	}

	/**
	 * The most serious state among some open problems.
	 *
	 * @param array[] $events Event rows.
	 * @return string critical, warning or ok.
	 */
	private static function worst( array $events ) {
		$severities = wp_list_pluck( $events, 'severity' );

		if ( in_array( 'critical', $severities, true ) ) {
			return 'critical';
		}

		return in_array( 'warning', $severities, true ) ? 'warning' : 'ok';
	}
}
