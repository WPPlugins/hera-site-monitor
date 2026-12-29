/**
 * Connect Telegram: ask this site for a one-time code from HeraPress, then
 * show it as a QR code, a link and the code itself. What changes in the panel
 * is spoken once through wp.a11y, which is why the panel is no live region. The code reaches only
 * this browser. Once it runs out, the panel offers a new one. The person
 * confirms in Telegram, and the open screen reloads once HeraPress says a
 * chat is linked (admin/js/hsmon-hub.js), while that screen still watches.
 *
 * @package HeraSiteMonitor
 */
( function () {
	var data = window.hsmonTelegram;
	var box = document.getElementById( 'hsmon-telegram' );
	if ( ! data || ! box || ! window.fetch ) {
		return;
	}

	var start = box.querySelector( '.hsmon-telegram__start' );
	var panel = box.querySelector( '.hsmon-telegram__panel' );
	var expiry = null;
	start.hidden = false;
	start.addEventListener( 'click', function () {
		ask( start );
	} );
	document.addEventListener( 'hsmon-hub-stopped', stopped );

	function ask( button ) {
		button.disabled = true;
		var body = new window.FormData();
		body.append( 'action', data.action );
		body.append( '_ajax_nonce', data.nonce );

		window.fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					refused( result && result.data && result.data.message ? result.data.message : data.text.failed );
					return;
				}
				show( result.data );
			} )
			.catch( function () {
				refused( data.text.failed );
			} );
	}

	function refused( message ) {
		window.clearTimeout( expiry );
		var focused = document.activeElement;
		start.hidden = false;
		start.disabled = false;
		fill( [ line( 'p', message ) ] );
		// The button lost focus while it was turned off, or a Get a new code button inside the panel went.
		if ( ! focused || focused === document.body || box.contains( focused ) ) {
			start.focus();
		}
		speak( message );
	}

	function show( code ) {
		var parts = [ line( 'p', data.text.scan ) ];

		if ( window.qrcode ) {
			var qr = window.qrcode( 0, 'M' );
			qr.addData( code.deep_link );
			qr.make();
			var figure = document.createElement( 'div' );
			figure.className = 'hsmon-telegram__qr';
			// The library escapes the title; the rest of the SVG is the code's squares.
			figure.innerHTML = qr.createSvgTag( { cellSize: 4, margin: 2, scalable: true, title: data.text.qr } );
			parts.push( figure );
		}

		var links = document.createElement( 'p' );
		links.className = 'hsmon-telegram__links';
		links.appendChild( link( code.deep_link, data.text.open, 'button button-primary' ) );
		if ( code.group_link ) {
			links.appendChild( link( code.group_link, data.text.group, '' ) );
		}
		parts.push( links );

		var typed = line( 'p', '' );
		var words = data.text.code.split( '%s' );
		typed.appendChild( document.createTextNode( words[ 0 ] ) );
		var strong = document.createElement( 'code' );
		strong.textContent = code.code;
		typed.appendChild( strong );
		typed.appendChild( document.createTextNode( words[ 1 ] || '' ) );
		parts.push( typed );

		var note = line( 'p', data.text.expires );
		note.className = 'hsmon-hub__meta hsmon-telegram__note';
		parts.push( note );

		var focused = document.activeElement;
		fill( parts );
		start.hidden = true;
		// Hiding the button would drop keyboard focus to the page: it goes to the panel, and the instruction is spoken.
		if ( ! focused || focused === document.body || box.contains( focused ) ) {
			panel.focus();
		}
		speak( data.text.scan + ' ' + data.text.code.replace( '%s', code.code ) );
		if ( window.hsmonHub ) {
			window.hsmonHub.waitTelegram = true;
			if ( window.hsmonHub.watchAgain ) {
				window.hsmonHub.watchAgain();
			}
		}
		window.clearTimeout( expiry );
		expiry = window.setTimeout( expired, Math.max( 0, Number( code.expires_in ) || 0 ) * 1000 );
	}

	function expired() {
		// Focus inside the panel would be lost when its content goes.
		var focused = document.activeElement;
		var keep = ! focused || focused === document.body || box.contains( focused );
		var renew = document.createElement( 'button' );
		renew.type = 'button';
		renew.className = 'button';
		renew.textContent = data.text.renew;
		renew.addEventListener( 'click', function () {
			ask( renew );
		} );
		var again = line( 'p', '' );
		again.appendChild( renew );
		fill( [ line( 'p', data.text.expired ), again ] );
		if ( keep ) {
			panel.focus();
		}
		speak( data.text.expired );
	}

	function stopped() {
		if ( panel.hidden ) {
			return;
		}
		var note = panel.querySelector( '.hsmon-telegram__note' );
		if ( note ) {
			panel.removeChild( note );
		}
		var reload = document.createElement( 'button' );
		reload.type = 'button';
		reload.className = 'button-link';
		reload.textContent = data.text.reload;
		reload.addEventListener( 'click', function () {
			var url = new window.URL( window.location.href );
			url.searchParams.delete( 'hsmon_notice' );
			window.location.replace( url.toString() );
		} );
		var said = line( 'p', data.text.stopped + ' ' );
		said.className = 'hsmon-hub__meta';
		said.appendChild( reload );
		panel.appendChild( said );
		speak( data.text.stopped );
	}

	function speak( text ) {
		if ( window.wp && window.wp.a11y ) {
			window.wp.a11y.speak( text );
		}
	}

	function fill( parts ) {
		panel.textContent = '';
		parts.forEach( function ( part ) {
			panel.appendChild( part );
		} );
		panel.hidden = false;
	}

	function line( tag, text ) {
		var element = document.createElement( tag );
		element.textContent = text;
		return element;
	}

	function link( href, text, className ) {
		var anchor = document.createElement( 'a' );
		anchor.href = href;
		anchor.target = '_blank';
		anchor.rel = 'noopener';
		anchor.textContent = text;
		if ( className ) {
			anchor.className = className;
		}
		return anchor;
	}
}() );
