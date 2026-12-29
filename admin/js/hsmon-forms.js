/**
 * Two forms of the Site Monitor screens. Check pages now says what runs and
 * how long it may take, and cannot be sent twice while the check runs inside
 * the request. Disconnect asks first, the way WordPress asks before a
 * permanent delete. Without this script both forms still work.
 *
 * @package HeraSiteMonitor
 */
( function () {
	Array.prototype.forEach.call( document.querySelectorAll( 'form[data-hsmon-confirm]' ), function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( ! window.confirm( form.getAttribute( 'data-hsmon-confirm' ) ) ) {
				event.preventDefault();
			}
		} );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( 'form[data-hsmon-busy]' ), function ( form ) {
		var sent = false;
		var button = form.querySelector( '[type="submit"]' );
		var status = form.querySelector( '.hsmon-busy' );

		function busy( on ) {
			sent = on;
			if ( button ) {
				button.disabled = on;
			}
			if ( status ) {
				status.textContent = on ? form.getAttribute( 'data-hsmon-busy' ) : '';
			}
		}

		form.addEventListener( 'submit', function ( event ) {
			if ( sent ) {
				event.preventDefault();
				return;
			}
			busy( true );
		} );
		// Back to this screen from the browser's history, the button works again.
		window.addEventListener( 'pageshow', function ( event ) {
			if ( event.persisted ) {
				busy( false );
			}
		} );
	} );
}() );
