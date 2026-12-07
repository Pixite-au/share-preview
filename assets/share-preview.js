( function () {
	'use strict';

	var cfg = window.sharePreview || {};

	function toggleDate( select ) {
		var wrap = select.closest( 'p' ).nextElementSibling;
		if ( wrap && wrap.classList.contains( 'sp-date-wrap' ) ) {
			wrap.hidden = select.value !== 'custom';
		}
	}

	function setBusy( box, busy ) {
		box.classList.toggle( 'is-busy', busy );
		box.querySelectorAll( 'button, select, input' ).forEach( function ( el ) {
			el.disabled = busy;
		} );
	}

	function showError( box, message ) {
		var old = box.querySelector( '.sp-error' );
		if ( old ) {
			old.remove();
		}
		var p = document.createElement( 'p' );
		p.className = 'sp-error';
		p.setAttribute( 'role', 'alert' );
		p.textContent = message || cfg.error;
		box.prepend( p );
	}

	function copy( box, button ) {
		var input = box.querySelector( '.sp-url' );
		if ( ! input ) {
			return;
		}
		var done = function () {
			var label = button.textContent;
			button.textContent = cfg.copied;
			setTimeout( function () {
				button.textContent = label;
			}, 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( input.value ).then( done );
		} else {
			input.select();
			document.execCommand( 'copy' );
			done();
		}
	}

	function send( box, op, scope ) {
		var data = new FormData();
		data.append( 'action', 'share_preview' );
		data.append( 'nonce', cfg.nonce );
		data.append( 'post_id', box.dataset.postId );
		data.append( 'op', op );

		var select = scope.querySelector( '.sp-expiry' );
		var date = scope.querySelector( '.sp-date' );
		if ( select ) {
			data.append( 'expiry', select.value );
		}
		if ( date ) {
			data.append( 'date', date.value );
		}

		setBusy( box, true );
		fetch( cfg.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( json ) {
				setBusy( box, false );
				if ( json && json.success ) {
					box.innerHTML = json.data.html;
				} else {
					showError( box, json && json.data && json.data.message );
				}
			} )
			.catch( function () {
				setBusy( box, false );
				showError( box );
			} );
	}

	document.addEventListener( 'change', function ( e ) {
		if ( e.target.matches( '.sp-box .sp-expiry' ) ) {
			toggleDate( e.target );
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '.sp-box [data-sp-op]' );
		if ( ! button ) {
			return;
		}
		e.preventDefault();

		var box = button.closest( '.sp-box' );
		var op = button.dataset.spOp;

		if ( op === 'copy' ) {
			copy( box, button );
			return;
		}
		if ( button.dataset.spConfirm && ! window.confirm( button.dataset.spConfirm ) ) {
			return;
		}
		// Read the expiry from the part of the box the button sits in.
		send( box, op, button.closest( 'details' ) || box );
	} );
} )();
