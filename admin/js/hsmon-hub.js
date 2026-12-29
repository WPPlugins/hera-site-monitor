/**
 * While the site is connected to HeraPress, ask now and then whether the
 * connection still stands, and reload once HeraPress has ended it, so a
 * disconnect in the HeraPress dashboard shows here within a minute. The
 * overview also reloads once HeraPress's first results have arrived, once
 * the new screenshots asked for are in, once a Telegram chat is linked, once
 * HeraPress's view of the site changed or became current again, and once new
 * links replace screenshot links that had run out. The watch ends after
 * maxWait; a new Telegram code starts it again. A question waits for the
 * answer to the last one, and after a failure, or while this site cannot
 * reach HeraPress, the next one waits twice as long, up to 8 times.
 *
 * @package HeraSiteMonitor
 */
( function () {
	var data = window.hsmonHub;
	if ( ! data || ! window.fetch ) {
		return;
	}

	var started = Date.now();
	var done = true;
	var leaving = false;
	var timer = null;
	var pending = false;
	var failures = 0;

	data.watchAgain = function () {
		started = Date.now();
		if ( done && ! leaving ) {
			watch();
		}
	};

	watch();
	ask();

	function watch() {
		done = false;
		later();
		// Coming back from the HeraPress dashboard in another tab asks at once.
		document.addEventListener( 'visibilitychange', ask );
	}

	function later() {
		window.clearTimeout( timer );
		timer = window.setTimeout( tick, data.interval * Math.pow( 2, Math.min( failures, 3 ) ) );
	}

	function tick() {
		if ( done ) {
			return;
		}
		if ( document.hidden || pending ) {
			later();
			return;
		}
		ask();
	}

	function ask() {
		if ( done || document.hidden || pending ) {
			return;
		}
		if ( Date.now() - started > data.maxWait ) {
			stop();
			document.dispatchEvent( new window.CustomEvent( 'hsmon-hub-stopped' ) );
			return;
		}

		var body = new window.FormData();
		body.append( 'action', data.action );
		body.append( '_ajax_nonce', data.nonce );
		pending = true;

		window.fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					failures++;
					return;
				}
				failures = false === result.data.reachable ? failures + 1 : 0;
				if ( done ) {
					return;
				}
				var changed = typeof data.outside === 'string' && typeof result.data.outside === 'string' && result.data.outside !== data.outside;
				var renewed = data.expired && false === result.data.expired;
				var said = '';
				if ( data.waitShots && ! result.data.waiting ) {
					said = data.text.shots;
				} else if ( data.waitTelegram && result.data.telegram ) {
					said = data.text.telegram;
				}
				if ( ! result.data.connected || ( data.waitData && result.data.monitor ) || said || changed || renewed ) {
					stop();
					leaving = true;
					reload( said );
				}
			} )
			.catch( function () {
				failures++;
			} )
			.then( function () {
				pending = false;
				if ( ! done ) {
					later();
				}
			} );
	}

	function reload( said ) {
		var url = new window.URL( window.location.href );
		// A notice from an earlier action would show again after the reload.
		url.searchParams.delete( 'hsmon_notice' );
		if ( said && window.wp && window.wp.a11y ) {
			window.wp.a11y.speak( said );
			// Time for a screen reader to say it before the screen reloads.
			window.setTimeout( function () {
				go( url );
			}, 1500 );
			return;
		}
		go( url );
	}

	// An address that differs from this one only after the # would only scroll the screen, not reload it.
	function go( url ) {
		if ( url.href.split( '#' )[ 0 ] === window.location.href.split( '#' )[ 0 ] ) {
			window.location.reload();
		} else {
			window.location.replace( url.href );
		}
	}

	function stop() {
		done = true;
		window.clearTimeout( timer );
		document.removeEventListener( 'visibilitychange', ask );
	}
}() );
