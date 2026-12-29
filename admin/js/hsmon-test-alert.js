/**
 * Send a test alert in the HeraPress card asks HeraPress without leaving the
 * screen, and says under the button that the alert is on its way or why not:
 * after a reload the screen would open at its top, away from the button.
 * Without this script the form is sent and the screen comes back to the button.
 *
 * @package HeraSiteMonitor
 */
( function () {
	var data = window.hsmonTestAlert;
	var box = document.getElementById( 'hsmon-test-alert' );
	if ( ! data || ! box || ! window.fetch || ! window.FormData ) {
		return;
	}
	var form = box.querySelector( 'form' );
	var button = form ? form.querySelector( '[type="submit"]' ) : null;
	var meta = box.querySelector( '.hsmon-test-alert__meta' );
	var said = box.querySelector( '.hsmon-test-alert__said' );
	if ( ! button || ! meta || ! said ) {
		return;
	}
	var sending = false;

	function say( type, text ) {
		said.className = 'hsmon-test-alert__said hsmon-test-alert__said--' + type;
		said.textContent = text;
		said.hidden = false;
		if ( 'busy' !== type && window.wp && window.wp.a11y ) {
			window.wp.a11y.speak( text );
		}
	}

	form.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		if ( sending ) {
			return;
		}
		// Not turned off while it waits, so keyboard focus stays on it; a second click meanwhile is ignored.
		sending = true;
		say( 'busy', data.text.sending );

		window.fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: new window.FormData( form ) } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( result ) {
				var answer = result && result.data;
				if ( ! answer || ! answer.message ) {
					throw new Error( 'no answer' );
				}
				say( answer.type, answer.message );
				if ( answer.meta ) {
					meta.textContent = answer.meta;
				}
				if ( answer.none ) {
					// Focus would fall back to the page once the button turns off.
					if ( document.activeElement === button ) {
						said.tabIndex = -1;
						said.focus();
					}
					button.disabled = true;
				}
			} )
			.catch( function () {
				// An expired nonce, a lost connection or an answer that is not HeraPress's: the test may have gone.
				say( 'warning', data.text.failed );
			} )
			.then( function () {
				sending = false;
			} );
	} );
}() );
