/**
 * Browser print page glue.
 *
 * Waits for ReceiptKit's hosted renderer (window.ReceiptKitBrowserPrint), renders
 * the inlined template + receipt data to SVG, shows a preview, and drives the
 * Print / Download buttons. After a print, logs it to the order via admin-ajax.
 *
 * Receipts in Japanese, Chinese, Korean, Arabic, Thai … need fonts the
 * renderer downloads on demand (a Japanese face is 4–5 MB). With a renderer
 * that reports it (onFontProgress, 2026-09-30) the status line says
 * "Preparing fonts… 45%". If one cannot be downloaded the renderer refuses
 * (the receipt would print with characters missing): the page says so and
 * offers Retry; Print stays disabled.
 */
( function () {
	'use strict';

	var cfg = window.rkwcBrowserPrint || {};
	var i18n = cfg.i18n || {};

	var statusEl   = document.getElementById( 'rkwc-print-status' );
	var previewEl  = document.getElementById( 'rkwc-print-preview' );
	var printBtn   = document.getElementById( 'rkwc-print-btn' );
	var downloadBt = document.getElementById( 'rkwc-download-btn' );

	if ( ! cfg.ok || ! statusEl || ! previewEl ) {
		return;
	}

	function setStatus( text, cls ) {
		statusEl.textContent = text || '';
		statusEl.className = 'rkwc-print-status' + ( cls ? ' is-' + cls : '' );
	}

	var noticeEl = null;

	/* onRetry: adds a Retry button that clears the notice and calls it. */
	function showError( text, onRetry ) {
		setStatus( text, 'error' );
		clearError();
		var notice = document.createElement( 'div' );
		notice.className = 'notice notice-error inline';
		var p = document.createElement( 'p' );
		p.textContent = text;
		if ( onRetry ) {
			var retry = document.createElement( 'button' );
			retry.type = 'button';
			retry.className = 'button button-small rkwc-retry';
			retry.textContent = i18n.retry || 'Retry';
			retry.style.marginInlineStart = '8px';
			retry.addEventListener( 'click', function () {
				clearError();
				onRetry();
			} );
			p.appendChild( document.createTextNode( ' ' ) );
			p.appendChild( retry );
		}
		notice.appendChild( p );
		previewEl.parentNode.insertBefore( notice, previewEl );
		noticeEl = notice;
	}

	function clearError() {
		if ( noticeEl && noticeEl.parentNode ) {
			noticeEl.parentNode.removeChild( noticeEl );
		}
		noticeEl = null;
	}

	/* "Preparing fonts… 45%" while the renderer downloads fonts the receipt needs. */
	function onFontProgress( p ) {
		if ( ! p || ! p.loading ) {
			return;
		}
		var big = p.percent !== null && p.percent !== undefined && p.total && p.total >= 1000000;
		setStatus(
			big
				? ( i18n.preparingPct || 'Preparing fonts… %s%%' ).replace( '%s', String( p.percent ) ).replace( '%%', '%' )
				: ( i18n.preparing || 'Preparing fonts…' ),
			'busy'
		);
	}

	/* Wait for the hosted renderer; it is enqueued before this file, but a slow
	   or blocked network must degrade to a clear message, not a blank page. */
	function waitForRenderer( attempts ) {
		if ( window.ReceiptKitBrowserPrint && typeof window.ReceiptKitBrowserPrint.render === 'function' ) {
			return Promise.resolve( window.ReceiptKitBrowserPrint );
		}
		if ( attempts <= 0 ) {
			return Promise.reject( new Error( i18n.scriptError || 'Could not load the ReceiptKit renderer.' ) );
		}
		return new Promise( function ( resolve ) {
			setTimeout( resolve, 150 );
		} ).then( function () {
			return waitForRenderer( attempts - 1 );
		} );
	}

	var rendered = null;

	function logPrint( ok, error ) {
		try {
			var body = new URLSearchParams();
			body.append( 'action', 'rkwc_log_browser_print' );
			body.append( '_wpnonce', cfg.logNonce || '' );
			body.append( 'order_id', String( cfg.orderId || 0 ) );
			body.append( 'refund_id', String( cfg.refundId || 0 ) );
			body.append( 'template_id', cfg.templateId || '' );
			body.append( 'template_name', cfg.templateName || '' );
			body.append( 'ok', ok ? '1' : '0' );
			if ( error ) {
				body.append( 'error', String( error ).slice( 0, 300 ) );
			}
			fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString(),
				keepalive: true
			} ).catch( function () {} );
		} catch ( e ) {
			/* logging must never break printing */
		}
	}

	/* Printer select: "browser" = this computer's print dialog; anything else is
	   a printer on the account, reached through the bridge via admin-ajax. */
	var printerSel = document.getElementById( 'rkwc-print-printer' );
	var destEl     = document.getElementById( 'rkwc-print-dest' );
	var MEMORY_KEY = 'rkwcPrintDestination';

	function selectedPrinter() {
		return printerSel ? printerSel.value : 'browser';
	}

	function selectedLabel() {
		var opt = printerSel && printerSel.options[ printerSel.selectedIndex ];
		return opt ? opt.textContent : '';
	}

	function hasOption( value ) {
		if ( ! printerSel ) {
			return false;
		}
		for ( var i = 0; i < printerSel.options.length; i++ ) {
			if ( printerSel.options[ i ].value === value ) {
				return true;
			}
		}
		return false;
	}

	/* One line under the toolbar says what Print will do with the selected
	   destination, so the route is visible before the first click, not after. */
	function syncDestination() {
		var browser = selectedPrinter() === 'browser';
		var label   = selectedLabel();
		if ( destEl ) {
			destEl.textContent = browser
				? ( i18n.destBrowser || '' )
				: ( i18n.destBridge || '' ).replace( '%s', label );
		}
		document.querySelectorAll( '[data-rkwc-tips]' ).forEach( function ( el ) {
			el.hidden = el.getAttribute( 'data-rkwc-tips' ) !== ( browser ? 'browser' : 'bridge' );
		} );
	}

	/* Remember the destination: in this browser (so "This computer" means this
	   computer) and as the store default (so the order screen agrees). */
	function rememberDestination() {
		var printer = selectedPrinter();
		try {
			window.localStorage.setItem( MEMORY_KEY, printer );
		} catch ( e ) {
			/* private mode etc. */
		}
		if ( ! cfg.defaultsAction || ! cfg.templateId ) {
			return;
		}
		var body = new URLSearchParams();
		body.append( 'action', cfg.defaultsAction );
		body.append( '_wpnonce', cfg.printNonce || '' );
		body.append( 'template_id', cfg.templateId );
		body.append( 'printer', printer );
		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
			keepalive: true
		} ).catch( function () {} );
	}

	if ( printerSel ) {
		// A link that named a printer wins; otherwise this browser's last choice.
		if ( ! cfg.printerExplicit ) {
			try {
				var remembered = window.localStorage.getItem( MEMORY_KEY );
				if ( remembered && hasOption( remembered ) ) {
					printerSel.value = remembered;
				}
			} catch ( e ) {
				/* ignore */
			}
		}
		printerSel.addEventListener( 'change', function () {
			syncDestination();
			rememberDestination();
		} );
		syncDestination();
	}

	function bridgePrint() {
		printBtn.disabled = true;
		setStatus( i18n.sending || 'Sending to the printer…', 'busy' );
		rememberDestination();
		var body = new URLSearchParams();
		body.append( 'action', cfg.printAction || 'rkwc_print_now' );
		body.append( '_wpnonce', cfg.printNonce || '' );
		body.append( 'order_id', String( cfg.orderId || 0 ) );
		body.append( 'refund_id', String( cfg.refundId || 0 ) );
		body.append( 'template_id', cfg.templateId || '' );
		body.append( 'printer', selectedPrinter() );
		if ( cfg.sample ) {
			body.append( 'sample', '1' );
		}
		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( j && j.success ) {
					setStatus( ( j.data && j.data.message ) || 'Sent.', 'ok' );
				} else {
					setStatus( ( i18n.sendFailed || 'Print failed:' ) + ' ' + ( ( j && j.data && j.data.message ) || '' ), 'error' );
				}
			} )
			.catch( function () {
				setStatus( i18n.network || 'Could not reach the site. Try again.', 'error' );
			} )
			.then( function () {
				printBtn.disabled = false;
			} );
	}

	function doPrint( rk ) {
		if ( ! rendered ) {
			return;
		}
		if ( selectedPrinter() !== 'browser' ) {
			bridgePrint();
			return;
		}
		printBtn.disabled = true;
		setStatus( i18n.printing || 'Opening the print dialog…', 'busy' );
		rememberDestination();
		rk.print( { svg: rendered.svg, width: rendered.width, height: rendered.height, title: cfg.title || 'Receipt' } )
			.then( function () {
				setStatus( i18n.printed || 'Sent to the print dialog.', 'ok' );
				logPrint( true, '' );
			} )
			.catch( function ( err ) {
				var msg = ( err && err.message ) ? err.message : String( err );
				setStatus( ( i18n.renderError || 'Could not print:' ) + ' ' + msg, 'error' );
				logPrint( false, msg );
			} )
			.then( function () {
				printBtn.disabled = false;
			} );
	}

	function safeFilename() {
		var base = ( cfg.title || 'receipt' ).replace( /[^a-z0-9]+/gi, '-' ).replace( /^-+|-+$/g, '' ).toLowerCase();
		return ( base || 'receipt' ) + '.svg';
	}

	var buttonsBound = false;

	function start() {
		setStatus( i18n.loading || 'Rendering receipt…', 'busy' );
		rendered = null;
		printBtn.disabled = true;
		downloadBt.disabled = true;

		waitForRenderer( 80 )
			.then( function ( rk ) {
				// Sample prints fill fields the WooCommerce payload lacks from the
				// template's own property defaults, so a template built for other
				// data (a POS receipt, a label) previews like it does on the
				// dashboard. Real order prints never substitute example values.
				// onFontProgress is ignored by renderers that predate it.
				return rk.render( {
					template: cfg.template,
					data: cfg.data,
					fontBaseUrl: cfg.fontBaseUrl,
					fillFromDefaults: !! cfg.sample,
					onFontProgress: onFontProgress
				} ).then( function ( result ) {
					rendered = result;
					rk.mount( previewEl, { svg: result.svg, width: result.width, height: result.height } );
					printBtn.disabled = false;
					downloadBt.disabled = false;
					setStatus( i18n.ready || 'Ready to print.', 'ok' );

					if ( ! buttonsBound ) {
						buttonsBound = true;
						printBtn.addEventListener( 'click', function () {
							doPrint( rk );
						} );
						downloadBt.addEventListener( 'click', function () {
							if ( rendered ) {
								rk.download( { svg: rendered.svg, filename: safeFilename() } );
							}
						} );
					}

					// Auto-print only means "open the dialog now"; never auto-send to a bridge.
					if ( cfg.autoprint && selectedPrinter() === 'browser' ) {
						doPrint( rk );
					}
				} );
			} )
			.catch( function ( err ) {
				var msg = ( err && err.message ) ? err.message : String( err );
				if ( ! window.ReceiptKitBrowserPrint ) {
					showError( i18n.scriptError || msg );
				} else if ( err && err.code === 'font_download_failed' ) {
					// Nothing to print: the receipt would come out with characters missing.
					showError( i18n.fontFailed || msg, start );
				} else {
					showError( ( i18n.renderError || 'Could not render the receipt:' ) + ' ' + msg );
				}
			} );
	}

	start();
} )();
