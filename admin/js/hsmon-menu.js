/**
 * The Actions menus on the problem list: one open at a time, closed by a
 * click outside or the Escape key. Without this script each menu still opens
 * and closes on its own button.
 *
 * @package HeraSiteMonitor
 */
( function () {
	var menus = Array.prototype.slice.call( document.querySelectorAll( '.hsmon-menu' ) );
	if ( ! menus.length ) {
		return;
	}

	function closeAll( except ) {
		menus.forEach( function ( menu ) {
			if ( menu !== except ) {
				menu.open = false;
			}
		} );
	}

	menus.forEach( function ( menu ) {
		menu.addEventListener( 'toggle', function () {
			if ( menu.open ) {
				closeAll( menu );
			}
		} );
	} );

	document.addEventListener( 'click', function ( event ) {
		if ( ! event.target.closest( '.hsmon-menu' ) ) {
			closeAll( null );
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key ) {
			var open = menus.filter( function ( menu ) {
				return menu.open;
			} )[ 0 ];
			closeAll( null );
			if ( open ) {
				open.querySelector( 'summary' ).focus();
			}
		}
	} );
}() );
