/**
 * Settings page tabs (Print rules / Templates / Printers & bridges) and the
 * Templates tab's live thumbnails.
 *
 * Tabs: hash-based, no reload, remembered in localStorage (rkwc_settings_tab).
 * Thumbnails: rendered lazily the first time the Templates tab is shown, in
 * the browser, with ReceiptKit's hosted renderer and sample order data —
 * template JSON comes from admin-ajax (locally cached), fonts from the
 * ReceiptKit host. Each card renders once.
 */
( function () {
	'use strict';

	var cfg  = window.rkwcTemplates || {};
	var i18n = cfg.i18n || {};
	var LS_KEY = 'rkwc_settings_tab';

	/* ── Tabs ─────────────────────────────────────────────────────────── */
	var tabs   = Array.prototype.slice.call( document.querySelectorAll( '[data-rkwc-tab]' ) );
	var panels = Array.prototype.slice.call( document.querySelectorAll( '.rkwc-tabpanel' ) );
	if ( ! tabs.length ) {
		return;
	}
	var listeners = [];

	function activate( key, push ) {
		var found = false;
		tabs.forEach( function ( t ) {
			var on = t.getAttribute( 'data-rkwc-tab' ) === key;
			if ( on ) {
				found = true;
			}
			t.classList.toggle( 'nav-tab-active', on );
			t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
		} );
		if ( ! found ) {
			return activate( 'rules', push );
		}
		panels.forEach( function ( p ) {
			p.hidden = p.id !== 'rkwc-tab-' + key;
		} );
		try {
			localStorage.setItem( LS_KEY, key );
		} catch ( e ) { /* storage unavailable */ }
		if ( push && window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', '#' + key );
		}
		listeners.forEach( function ( fn ) { fn( key ); } );
	}

	tabs.forEach( function ( t ) {
		t.addEventListener( 'click', function ( ev ) {
			ev.preventDefault();
			activate( t.getAttribute( 'data-rkwc-tab' ), true );
		} );
	} );
	window.addEventListener( 'hashchange', function () {
		var key = ( window.location.hash || '' ).replace( '#', '' );
		if ( key ) {
			activate( key, false );
		}
	} );

	var initial = ( window.location.hash || '' ).replace( '#', '' );
	if ( ! initial ) {
		try {
			initial = localStorage.getItem( LS_KEY ) || '';
		} catch ( e ) { /* storage unavailable */ }
	}
	activate( initial || 'rules', false );

	/* ── Templates tab thumbnails ─────────────────────────────────────── */
	var cards = Array.prototype.slice.call( document.querySelectorAll( '[data-rkwc-tplcard]' ) );
	var started = false;

	function waitForRenderer( attempts ) {
		if ( window.ReceiptKitBrowserPrint && typeof window.ReceiptKitBrowserPrint.render === 'function' ) {
			return Promise.resolve( window.ReceiptKitBrowserPrint );
		}
		if ( attempts <= 0 ) {
			return Promise.reject( new Error( i18n.scriptError || 'Could not load the ReceiptKit renderer.' ) );
		}
		return new Promise( function ( resolve ) { setTimeout( resolve, 150 ); } ).then( function () {
			return waitForRenderer( attempts - 1 );
		} );
	}

	function fetchTemplate( id ) {
		var body = new URLSearchParams();
		body.append( 'action', cfg.action || 'rkwc_get_template' );
		body.append( '_wpnonce', cfg.nonce || '' );
		body.append( 'template_id', id );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) { return r.json(); } ).then( function ( j ) {
			if ( j && j.success && j.data && j.data.template ) {
				return j.data.template;
			}
			throw new Error( ( j && j.data && j.data.message ) || 'Error' );
		} );
	}

	function cardError( card, text ) {
		var thumb = card.querySelector( '.rkwc-tplcard__thumb' );
		if ( thumb ) {
			thumb.innerHTML = '';
			thumb.classList.add( 'is-error' );
		}
		var err = card.querySelector( '[data-rkwc-tpl-error]' );
		if ( err ) {
			err.textContent = text;
			err.hidden = false;
		}
	}

	function renderCard( rk, card ) {
		if ( card.getAttribute( 'data-rendered' ) ) {
			return Promise.resolve();
		}
		card.setAttribute( 'data-rendered', '1' );
		var id    = card.getAttribute( 'data-template-id' );
		var name  = card.getAttribute( 'data-template-name' ) || '';
		var thumb = card.querySelector( '.rkwc-tplcard__thumb' );
		var data  = /refund/i.test( name ) ? ( cfg.sampleRefund || cfg.sample ) : cfg.sample;

		return fetchTemplate( id ).then( function ( template ) {
			// Thumbnails are sample renders: fill fields the WooCommerce sample
			// lacks from the template's own defaults, as the sample page does.
			return rk.render( { template: template, data: data || {}, fontBaseUrl: cfg.fontBaseUrl, fillFromDefaults: true } );
		}, function ( err ) {
			cardError( card, ( i18n.loadFailed || 'Could not load this template:' ) + ' ' + ( ( err && err.message ) || '' ) );
			return null;
		} ).then( function ( result ) {
			if ( ! result ) {
				return;
			}
			thumb.innerHTML = '';
			thumb.classList.add( 'is-ready' );
			rk.mount( thumb, { svg: result.svg, width: result.width, height: result.height } );
		}, function ( err ) {
			cardError( card, ( i18n.renderError || 'Could not render the preview:' ) + ' ' + ( ( err && err.message ) || '' ) );
		} );
	}

	function renderAll() {
		if ( started || ! cards.length ) {
			return;
		}
		started = true;
		waitForRenderer( 80 ).then( function ( rk ) {
			// Three at a time so a big account does not fire everything at once.
			var queue = cards.slice();
			function next() {
				var card = queue.shift();
				if ( ! card ) {
					return Promise.resolve();
				}
				return renderCard( rk, card ).then( next, next );
			}
			return Promise.all( [ next(), next(), next() ] );
		} ).catch( function ( err ) {
			cards.forEach( function ( card ) {
				cardError( card, ( err && err.message ) || ( i18n.scriptError || 'Could not load the ReceiptKit renderer.' ) );
			} );
		} );
	}

	listeners.push( function ( key ) {
		if ( key === 'templates' ) {
			renderAll();
		}
	} );
	if ( ! document.getElementById( 'rkwc-tab-templates' ).hidden ) {
		renderAll();
	}
} )();
