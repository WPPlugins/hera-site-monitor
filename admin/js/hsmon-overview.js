/**
 * While a page check is pending, ask the site every few seconds when the pages
 * were last checked, and reload the overview once a newer check has run. Each
 * request also lets WordPress run its scheduled tasks on a quiet site. After
 * maxWait the screen stops asking and says to reload it.
 *
 * @package HeraSiteMonitor
 */
( function () {
	var data = window.hsmonOverview;
	if ( ! data || ! window.fetch ) {
		return;
	}

	var started = Date.now();
	var done = false;
	var timer = window.setInterval( ask, data.interval );

	function ask() {
		if ( done ) {
			return;
		}
		if ( Date.now() - started > data.maxWait ) {
			done = true;
			window.clearInterval( timer );
			Array.prototype.forEach.call( document.querySelectorAll( '.hsmon-waiting' ), function ( line ) {
				line.textContent = data.text.stopped;
			} );
			return;
		}
		if ( document.hidden ) {
			return;
		}

		var body = new window.FormData();
		body.append( 'action', data.action );
		body.append( '_ajax_nonce', data.nonce );

		window.fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( result ) {
				if ( ! done && result && result.success && result.data.checkedAt > data.checkedAt ) {
					done = true;
					window.clearInterval( timer );
					var url = new window.URL( window.location.href );
					// A notice from an earlier action would show again after the reload.
					url.searchParams.delete( 'hsmon_notice' );
					if ( window.wp && window.wp.a11y ) {
						window.wp.a11y.speak( data.text.done );
						// Time for a screen reader to say it before the screen reloads.
						window.setTimeout( function () {
							go( url );
						}, 1500 );
						return;
					}
					go( url );
				}
			} )
			.catch( function () {} );
	}

	// An address that differs from this one only after the # would only scroll the screen, not reload it.
	function go( url ) {
		if ( url.href.split( '#' )[ 0 ] === window.location.href.split( '#' )[ 0 ] ) {
			window.location.reload();
		} else {
			window.location.replace( url.href );
		}
	}
}() );
