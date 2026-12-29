/**
 * The Screenshots card: the Desktop and Mobile tabs (the WAI-ARIA tabs
 * pattern, with the arrow keys, Home and End), a click on a screen that holds
 * the whole page scrolled until a second click, and Show the change, which
 * takes the screen to each changed box in turn; a click on the screen brings
 * it back from there. Hovering scrolls a screen without this script, and with
 * reduced motion the stylesheet moves nothing gradually. Without the script
 * both devices show one after the other with nothing that acts like a control,
 * so the script makes them tab panels and each scrolling screen a button,
 * whose hint then mentions the click.
 *
 * @package HeraSiteMonitor
 */
( function () {
	var card = document.getElementById( 'hsmon-shots' );
	if ( ! card ) {
		return;
	}
	var tabs = Array.prototype.slice.call( card.querySelectorAll( '.hsmon-devtab' ) );
	var reduce = window.matchMedia ? window.matchMedia( '(prefers-reduced-motion: reduce)' ) : null;
	var resets = {};

	tabs.forEach( function ( tab ) {
		var panel = document.getElementById( tab.getAttribute( 'aria-controls' ) );
		if ( panel ) {
			panel.setAttribute( 'role', 'tabpanel' );
			panel.setAttribute( 'aria-labelledby', tab.id );
			panel.tabIndex = 0;
		}
	} );

	Array.prototype.forEach.call( card.querySelectorAll( 'div.hsmon-screen--scroll' ), function ( holder ) {
		var screen = document.createElement( 'button' );
		screen.type = 'button';
		screen.className = holder.className;
		screen.id = holder.id;
		screen.setAttribute( 'aria-pressed', 'false' );
		screen.setAttribute( 'aria-label', holder.getAttribute( 'data-label' ) );
		while ( holder.firstChild ) {
			screen.appendChild( holder.firstChild );
		}
		holder.parentNode.replaceChild( screen, holder );
		Array.prototype.forEach.call( screen.querySelectorAll( '.hsmon-hover[data-click]' ), function ( hint ) {
			hint.textContent = hint.getAttribute( 'data-click' );
		} );
	} );

	// The page and the thumb of the scroll track stop at the same share of the scroll.
	function moveTo( screen, at ) {
		Array.prototype.forEach.call( screen.querySelectorAll( '.hsmon-screen__page, .hsmon-screen__thumb' ), function ( part ) {
			part.style.top = at;
			part.style.transform = at ? 'translateY(-' + at + ')' : '';
		} );
	}

	function forget( screen ) {
		moveTo( screen, '' );
		if ( resets[ screen.id ] ) {
			resets[ screen.id ]();
		}
	}

	Array.prototype.forEach.call( card.querySelectorAll( 'button.hsmon-screen' ), function ( screen ) {
		screen.addEventListener( 'click', function () {
			// Show the change leaves the page where it stopped; a click then brings it back, not to the end.
			var back = '' !== screen.querySelector( '.hsmon-screen__page' ).style.top;
			forget( screen );
			screen.setAttribute( 'aria-pressed', back || 'true' === screen.getAttribute( 'aria-pressed' ) ? 'false' : 'true' );
		} );
	} );

	Array.prototype.forEach.call( card.querySelectorAll( '.hsmon-showchange' ), function ( show ) {
		var screen = document.getElementById( show.getAttribute( 'aria-controls' ) );
		var text = show.querySelector( '.hsmon-showchange__text' );
		var jumps = show.getAttribute( 'data-jumps' ).split( ' ' );
		var at = -1;
		if ( ! screen ) {
			return;
		}
		resets[ screen.id ] = function () {
			at = -1;
			text.textContent = show.getAttribute( 'data-first' );
		};
		show.addEventListener( 'click', function () {
			var box;
			at = ( at + 1 ) % jumps.length;
			screen.setAttribute( 'aria-pressed', 'false' );
			moveTo( screen, jumps[ at ] );
			text.textContent = show.getAttribute( at + 1 < jumps.length ? 'data-next' : 'data-first' );
			// When the frame sits partly off screen, as above the details on a phone, bring it into view.
			box = screen.getBoundingClientRect();
			if ( box.top < 0 || box.bottom > window.innerHeight ) {
				window.scrollBy( {
					top: box.top + box.height / 2 - window.innerHeight / 2,
					behavior: reduce && reduce.matches ? 'auto' : 'smooth',
				} );
			}
		} );
	} );

	function select( tab, focus ) {
		tabs.forEach( function ( other ) {
			var on = other === tab;
			var panel = document.getElementById( other.getAttribute( 'aria-controls' ) );
			var screen = panel ? panel.querySelector( 'button.hsmon-screen' ) : null;
			if ( ! on && screen && 'true' === other.getAttribute( 'aria-selected' ) ) {
				forget( screen );
				screen.setAttribute( 'aria-pressed', 'false' );
			}
			other.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			other.tabIndex = on ? 0 : -1;
			if ( panel ) {
				panel.classList.toggle( 'is-open', on );
			}
		} );
		if ( focus ) {
			tab.focus();
		}
	}

	tabs.forEach( function ( tab, i ) {
		tab.addEventListener( 'click', function () {
			select( tab, false );
		} );
		tab.addEventListener( 'keydown', function ( event ) {
			var next;
			switch ( event.key ) {
				case 'ArrowLeft':
					next = i - 1;
					break;
				case 'ArrowRight':
					next = i + 1;
					break;
				case 'Home':
					next = 0;
					break;
				case 'End':
					next = tabs.length - 1;
					break;
				default:
					return;
			}
			event.preventDefault();
			select( tabs[ ( next + tabs.length ) % tabs.length ], true );
		} );
	} );
}() );
