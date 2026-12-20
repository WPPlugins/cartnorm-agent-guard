/**
 * Agent Guard admin: copy buttons.
 */
( function () {
	'use strict';
	var cfg = window.cartnormAg || {};
	document.querySelectorAll( '.cartnorm-ag-copy' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var el = document.getElementById( btn.getAttribute( 'data-target' ) );
			if ( ! el ) {
				return;
			}
			var text = el.textContent;
			var done = function () {
				var old = btn.textContent;
				btn.textContent = cfg.copied || 'Copied';
				setTimeout( function () {
					btn.textContent = old;
				}, 1500 );
			};
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( done );
			} else {
				var ta = document.createElement( 'textarea' );
				ta.value = text;
				document.body.appendChild( ta );
				ta.select();
				document.execCommand( 'copy' );
				document.body.removeChild( ta );
				done();
			}
		} );
	} );
} )();
