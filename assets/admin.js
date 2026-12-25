/* EgyDevInfo Sign In with Google — copy buttons on the settings page. */
( function () {
	'use strict';
	var l10n = window.egydevinfoSiwgAdmin || { copied: 'Copied!', copyFailed: 'Press Ctrl+C to copy' };

	function flash( btn, text ) {
		var original = btn.getAttribute( 'data-label' ) || btn.textContent;
		btn.setAttribute( 'data-label', original );
		btn.textContent = text;
		window.setTimeout( function () {
			btn.textContent = original;
		}, 1800 );
	}

	function fallbackCopy( input ) {
		input.focus();
		input.select();
		try {
			return document.execCommand( 'copy' );
		} catch ( e ) {
			return false;
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var btn = event.target.closest ? event.target.closest( '.egydevinfo-siwg-copy__btn' ) : null;
		if ( ! btn ) {
			return;
		}
		event.preventDefault();
		var input = document.getElementById( btn.getAttribute( 'data-target' ) );
		if ( ! input ) {
			return;
		}
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( input.value ).then(
				function () {
					flash( btn, l10n.copied );
				},
				function () {
					flash( btn, fallbackCopy( input ) ? l10n.copied : l10n.copyFailed );
				}
			);
		} else {
			flash( btn, fallbackCopy( input ) ? l10n.copied : l10n.copyFailed );
		}
	} );
}() );
