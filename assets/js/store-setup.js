/**
 * "Setting up your receipts" card (RKWC_Store_Setup), shown once after
 * connecting. Runs the real steps over admin-ajax and ticks each as it
 * finishes: build the store's preview data (and pick its logo), send it to
 * ReceiptKit, then preview the Customer Receipt with it.
 *
 * Config: window.rkwcSetup (RKWC_Store_Setup::script_config()).
 */
( function () {
	'use strict';

	var cfg  = window.rkwcSetup || {};
	var i18n = cfg.i18n || {};

	function post( step ) {
		var body = new FormData();
		body.append( 'action', cfg.action );
		body.append( '_ajax_nonce', cfg.nonce );
		body.append( 'step', step );
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					throw new Error( ( j && j.data && j.data.message ) || '' );
				}
				return j.data || {};
			} );
	}

	function init( card ) {
		var q = function ( sel ) {
			return card.querySelector( sel );
		};
		var stepEl = function ( name ) {
			return card.querySelector( '[data-step="' + name + '"]' );
		};
		var set = function ( name, state, label ) {
			var el = stepEl( name );
			if ( ! el ) {
				return;
			}
			el.setAttribute( 'data-state', state );
			if ( label ) {
				el.querySelector( '.rkwc-setup__label' ).textContent = label;
			}
		};

		function fail( err ) {
			card.classList.add( 'is-error' );
			[ 'populate', 'logo', 'prepare' ].forEach( function ( s ) {
				if ( stepEl( s ).getAttribute( 'data-state' ) === 'active' ) {
					set( s, 'failed' );
				}
			} );
			var e = q( '[data-rkwc-setup-error]' );
			e.textContent = ( i18n.failed || '' ) + ( err && err.message ? ' (' + err.message + ')' : '' ) + ' ' + ( i18n.failedNote || '' );
			e.hidden = false;
			q( '[data-rkwc-setup-retry]' ).hidden = false;
		}

		// The preview browser: renders lazily, keeps each image once drawn.
		function showTemplates( list ) {
			var at = 0;
			var urls = {};
			var fig = q( '[data-rkwc-setup-preview]' );
			var img = q( '[data-rkwc-setup-img]' );
			var nav = q( '[data-rkwc-setup-pv-nav]' );
			var edit = q( '[data-rkwc-setup-edit]' );
			var show = function ( i ) {
				at = ( i + list.length ) % list.length;
				var t = list[ at ];
				q( '[data-rkwc-setup-pv-name]' ).textContent = t.name || '';
				q( '[data-rkwc-setup-pv-tag]' ).textContent = t.created ? ( i18n.created || '' ) : ( i18n.updated || '' );
				q( '[data-rkwc-setup-pv-count]' ).textContent = list.length > 1 ? ( i18n.position || '%1$d / %2$d' ).replace( '%1$d', at + 1 ).replace( '%2$d', list.length ) : '';
				edit.href = cfg.editBase + encodeURIComponent( t.id ) + '/edit';
				img.alt = t.name || i18n.previewAlt || '';
				if ( img.parentNode ) {
					img.parentNode.scrollTop = 0;
				}
				if ( urls[ t.id ] ) {
					img.src = urls[ t.id ];
					return;
				}
				img.removeAttribute( 'src' );
				var want = t.id;
				window.RKWCPreview.render( t.id, {}, { sample: true } ).then( function ( out ) {
					urls[ want ] = out.url;
					if ( list[ at ].id === want ) {
						img.src = out.url;
					}
					fig.hidden = false;
				} ).catch( function () {} );
			};
			nav.hidden = list.length < 2;
			q( '[data-rkwc-setup-pv-prev]' ).addEventListener( 'click', function () { show( at - 1 ); } );
			q( '[data-rkwc-setup-pv-next]' ).addEventListener( 'click', function () { show( at + 1 ); } );
			show( 0 );
		}

		function done( res ) {
			card.classList.add( 'is-ready' );
			q( '[data-rkwc-setup-title]' ).textContent = i18n.ready || '';
			q( '[data-rkwc-setup-steps]' ).hidden = true;
			var list = q( '[data-rkwc-setup-done]' );
			list.innerHTML = '';
			( res.summary || [] ).forEach( function ( line ) {
				var li = document.createElement( 'li' );
				li.textContent = line;
				list.appendChild( li );
			} );
			if ( res.hint ) {
				var hint = document.createElement( 'li' );
				hint.className = 'is-hint';
				hint.textContent = res.hint;
				list.appendChild( hint );
			}
			list.hidden = false;
			q( '[data-rkwc-setup-actions]' ).hidden = false;
			// The template to edit, else the templates list: never a dead "#".
			q( '[data-rkwc-setup-edit]' ).href = res.preview ? cfg.editBase + encodeURIComponent( res.preview ) + '/edit' : cfg.editBase;
			// Every template the connect created or updated, one at a time
			// (‹ › to browse); "Edit in designer" opens the one showing.
			var tpls = res.templates && res.templates.length ? res.templates : ( res.preview ? [ { id: res.preview, name: '', created: true } ] : [] );
			if ( tpls.length && window.RKWCPreview ) {
				showTemplates( tpls );
			}
		}

		function run() {
			card.classList.remove( 'is-error' );
			q( '[data-rkwc-setup-error]' ).hidden = true;
			q( '[data-rkwc-setup-retry]' ).hidden = true;
			set( 'populate', 'active' );
			set( 'logo', 'todo' );
			set( 'prepare', 'todo' );
			post( 'build' )
				.then( function ( built ) {
					set( 'populate', 'done' );
					set( 'logo', built.logo ? 'done' : 'skipped', built.logo ? '' : i18n.logoSkipped );
					set( 'prepare', 'active' );
					return post( 'send' );
				} )
				.then( function ( res ) {
					set( 'prepare', 'done' );
					// A beat on the finished checklist before the summary.
					setTimeout( function () {
						done( res );
					}, 600 );
				} )
				.catch( fail );
		}

		card.querySelector( '[data-rkwc-setup-again]' ).addEventListener( 'click', run );
		card.querySelectorAll( '[data-rkwc-setup-close]' ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				post( 'dismiss' ).catch( function () {} );
				card.remove();
			} );
		} );
		// The tabs sit below this card: switching to Printers alone changed
		// nothing on screen. Close the (finished) card and bring the tab up.
		card.querySelector( '[data-rkwc-setup-printers]' ).addEventListener( 'click', function ( ev ) {
			ev.preventDefault();
			post( 'dismiss' ).catch( function () {} );
			card.remove();
			window.location.hash = 'printers';
			var tab = document.querySelector( '[data-rkwc-tab="printers"]' );
			var target = ( tab && tab.parentElement ) || document.getElementById( 'rkwc-tab-printers' );
			if ( target ) {
				target.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		} );
		run();
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var card = document.querySelector( '[data-rkwc-setup]' );
		if ( card && cfg.ajaxUrl ) {
			init( card );
		}
	} );
} )();
