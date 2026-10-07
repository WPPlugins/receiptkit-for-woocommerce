/**
 * ReceiptKit for WooCommerce — "Diagnostics" on the Settings tab.
 *
 * "Show what will be sent" loads the report (wp_ajax_rkwc_diagnostics_preview)
 * into a read-only box with Copy and Download, so a store whose server can't
 * reach ReceiptKit can email it. "Send diagnostics" (shown when connected)
 * builds and sends it server-side (wp_ajax_rkwc_send_diagnostics) and shows
 * the code ReceiptKit returns.
 *
 * Config: window.rkwcDiagnostics (localized by class-rk-diagnostics.php).
 */
( function () {
	'use strict';

	var cfg = window.rkwcDiagnostics;
	var root = document.getElementById( 'rkwc-diagnostics' );
	if ( ! cfg || ! root ) {
		return;
	}
	var i18n = cfg.i18n || {};
	var sendBtn = root.querySelector( '[data-rkwc-diag-send]' );
	var toggle = root.querySelector( '[data-rkwc-diag-toggle]' );
	var status = root.querySelector( '.rkwc-diag__status' );
	var preview = document.getElementById( 'rkwc-diag-preview' );
	var box = preview.querySelector( 'textarea' );
	var copyBtn = root.querySelector( '[data-rkwc-diag-copy]' );
	var downloadBtn = root.querySelector( '[data-rkwc-diag-download]' );
	var loaded = false;

	function format( str, args ) {
		var i = 0;
		return String( str ).replace( /%(?:(\d+)\$)?s/g, function ( m, n ) {
			var v = n ? args[ Number( n ) - 1 ] : args[ i++ ];
			return v === undefined ? '' : String( v );
		} );
	}

	function setStatus( text, isError ) {
		status.textContent = text || '';
		status.classList.toggle( 'rkwc-diag__status--error', !! isError );
	}

	function post( action ) {
		var body = new URLSearchParams();
		body.set( 'action', action );
		body.set( 'nonce', cfg.nonce );
		return window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		} ).then( function ( res ) {
			return res.json().catch( function () {
				return { success: false, data: {} };
			} );
		} );
	}

	function errorText( json ) {
		var msg = json && json.data && json.data.message ? json.data.message : '';
		return msg ? format( i18n.failed || 'Could not send the diagnostics: %s', [ msg ] ) : ( i18n.network || 'Could not reach the site. Try again.' );
	}

	toggle.addEventListener( 'click', function () {
		var open = preview.hidden;
		preview.hidden = ! open;
		toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		toggle.textContent = open ? ( i18n.hide || 'Hide what will be sent' ) : ( i18n.show || 'Show what will be sent' );
		if ( ! open || loaded ) {
			return;
		}
		box.value = i18n.loading || 'Loading…';
		post( 'rkwc_diagnostics_preview' ).then( function ( json ) {
			if ( json && json.success && json.data && typeof json.data.json === 'string' ) {
				box.value = json.data.json;
				loaded = true;
			} else {
				box.value = '';
				setStatus( errorText( json ), true );
			}
		}, function () {
			box.value = '';
			setStatus( i18n.network || 'Could not reach the site. Try again.', true );
		} );
	} );

	copyBtn.addEventListener( 'click', function () {
		if ( ! loaded ) {
			return;
		}
		var done = function () {
			setStatus( i18n.copied || 'Copied', false );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( box.value ).then( done, function () {
				box.select();
			} );
		} else {
			box.select();
			try {
				if ( document.execCommand( 'copy' ) ) {
					done();
				}
			} catch ( e ) {
				// The text stays selected for a manual copy.
			}
		}
	} );

	downloadBtn.addEventListener( 'click', function () {
		if ( ! loaded ) {
			return;
		}
		var url = URL.createObjectURL( new Blob( [ box.value ], { type: 'application/json' } ) );
		var a = document.createElement( 'a' );
		a.href = url;
		a.download = 'receiptkit-diagnostics.json';
		document.body.appendChild( a );
		a.click();
		a.remove();
		window.setTimeout( function () {
			URL.revokeObjectURL( url );
		}, 1000 );
	} );

	if ( sendBtn ) {
		sendBtn.addEventListener( 'click', function () {
			var label = sendBtn.textContent;
			sendBtn.disabled = true;
			sendBtn.textContent = i18n.sending || 'Sending…';
			setStatus( '', false );
			post( 'rkwc_send_diagnostics' ).then( function ( json ) {
				if ( json && json.success && json.data && json.data.code ) {
					setStatus( format( i18n.sent || 'Sent. Your code is %1$s — include it when you email %2$s.', [ json.data.code, i18n.email || 'support@receiptkit.io' ] ), false );
					// Show exactly what went.
					if ( typeof json.data.json === 'string' ) {
						box.value = json.data.json;
						loaded = true;
					}
				} else {
					setStatus( errorText( json ), true );
				}
			}, function () {
				setStatus( i18n.network || 'Could not reach the site. Try again.', true );
			} ).then( function () {
				sendBtn.disabled = false;
				sendBtn.textContent = label;
			} );
		} );
	}
} )();
