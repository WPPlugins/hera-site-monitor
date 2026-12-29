/**
 * The page picker on the settings screen: a search that adds pages to the
 * list, a live count, and no more additions once the list is full. Without
 * this script the list, the suggestions and the address field still work.
 *
 * @package HeraSiteMonitor
 */
( function () {
	var data = window.hsmonSettings;
	var picker = document.querySelector( '.hsmon-picker' );
	if ( ! data || ! picker || ! window.fetch ) {
		return;
	}

	var name = data.field + '[]';
	var chosen = picker.querySelector( '.hsmon-picker__chosen' );
	var count = picker.querySelector( '.hsmon-picker__count' );
	var full = picker.querySelector( '.hsmon-picker__full' );
	var search = picker.querySelector( '.hsmon-picker__search' );
	var find = search.querySelector( 'input' );
	var results = search.querySelector( '.hsmon-picker__results' );
	var add = picker.querySelector( '.hsmon-picker__add input' );
	var timer = null;
	var asked = 0;

	search.hidden = false;

	function boxes() {
		return Array.prototype.slice.call( picker.querySelectorAll( 'input[type="checkbox"]' ) );
	}

	function addresses() {
		return boxes().filter( function ( box ) {
			return box.checked;
		} ).map( function ( box ) {
			return box.value;
		} );
	}

	function update() {
		var n = addresses().length + ( add.value.trim() ? 1 : 0 );
		var isFull = n >= data.max;
		count.textContent = data.count.replace( '%1$s', n ).replace( '%2$s', data.max );
		full.hidden = ! isFull;
		find.disabled = isFull;
		add.disabled = isFull && ! add.value.trim();
		boxes().forEach( function ( box ) {
			box.disabled = isFull && ! box.checked;
		} );
		if ( isFull ) {
			results.hidden = true;
		}
	}

	function choose( item ) {
		if ( addresses().indexOf( item.address ) === -1 ) {
			var existing = boxes().filter( function ( box ) {
				return box.value === item.address;
			} )[ 0 ];
			if ( existing ) {
				existing.checked = true;
			} else {
				var li = document.createElement( 'li' );
				var label = document.createElement( 'label' );
				var box = document.createElement( 'input' );
				var address = document.createElement( 'span' );
				box.type = 'checkbox';
				box.name = name;
				box.value = item.address;
				box.checked = true;
				address.className = 'hsmon-picker__address';
				address.textContent = item.address;
				label.appendChild( box );
				label.appendChild( document.createTextNode( ' ' ) );
				if ( item.label ) {
					var kind = document.createElement( 'span' );
					kind.className = 'hsmon-picker__kind';
					kind.textContent = item.label;
					label.appendChild( kind );
					label.appendChild( document.createTextNode( ' ' ) );
				}
				label.appendChild( address );
				li.appendChild( label );
				chosen.appendChild( li );
			}
		}
		find.value = '';
		results.hidden = true;
		update();
		find.focus();
	}

	function show( items ) {
		results.textContent = '';
		var taken = addresses();
		var fresh = items.filter( function ( item ) {
			return taken.indexOf( item.address ) === -1;
		} );
		if ( ! fresh.length ) {
			var none = document.createElement( 'li' );
			none.className = 'hsmon-picker__none';
			none.textContent = data.none;
			results.appendChild( none );
		}
		fresh.forEach( function ( item ) {
			var li = document.createElement( 'li' );
			var button = document.createElement( 'button' );
			var title = document.createElement( 'span' );
			var meta = document.createElement( 'span' );
			button.type = 'button';
			title.className = 'hsmon-picker__title';
			title.textContent = item.label;
			meta.className = 'hsmon-picker__meta';
			meta.textContent = item.kind + ' · ' + item.address;
			button.appendChild( title );
			button.appendChild( meta );
			button.addEventListener( 'click', function () {
				choose( { label: item.label, address: item.address } );
			} );
			li.appendChild( button );
			results.appendChild( li );
		} );
		results.hidden = false;
	}

	function ask( term ) {
		var ticket = ++asked;
		var body = new window.FormData();
		body.append( 'action', data.action );
		body.append( '_ajax_nonce', data.nonce );
		body.append( 'term', term );

		window.fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( answer ) {
				// An answer to an older search arrives after the newer one: drop it.
				if ( ticket === asked && answer && answer.success ) {
					show( answer.data );
				}
			} )
			.catch( function () {} );
	}

	find.addEventListener( 'input', function () {
		window.clearTimeout( timer );
		var term = find.value.trim();
		if ( term.length < 2 ) {
			results.hidden = true;
			return;
		}
		timer = window.setTimeout( function () {
			ask( term );
		}, 300 );
	} );

	// Enter in the search would submit the settings form.
	find.addEventListener( 'keydown', function ( event ) {
		if ( 'Enter' === event.key ) {
			event.preventDefault();
			var first = results.querySelector( 'button' );
			if ( ! results.hidden && first ) {
				first.click();
			}
		} else if ( 'Escape' === event.key ) {
			results.hidden = true;
		}
	} );

	picker.addEventListener( 'change', update );
	add.addEventListener( 'input', update );
	update();
}() );
