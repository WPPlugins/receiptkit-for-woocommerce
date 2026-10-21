/**
 * Manual printing on the order screens.
 *
 *  - Chooser (meta box + orders-list popover): Receipt + Printer + Print.
 *    "This computer" opens the browser print page in a new tab; a named
 *    printer prints through the bridge via admin-ajax, in place.
 *  - Orders list: the row's Print button uses the store default in one click;
 *    the caret opens the chooser.
 *
 * Handlers are bound on our own elements and stop propagation: WooCommerce
 * binds delegated click handlers on the orders table (row preview, etc.) that
 * would otherwise act on clicks inside the popover.
 */
( function () {
	'use strict';

	var cfg     = window.rkwcOrderUi || {};
	var i18n    = cfg.i18n || {};
	var BROWSER = cfg.browserPrinter || 'browser';

	function withParams( base, sel ) {
		try {
			var u = new URL( base, window.location.origin );
			if ( sel.template ) {
				u.searchParams.set( 'template', sel.template );
			}
			if ( sel.refund && sel.refund !== '0' ) {
				u.searchParams.set( 'refund', sel.refund );
			} else {
				u.searchParams.delete( 'refund' );
			}
			if ( sel.printer ) {
				u.searchParams.set( 'printer', sel.printer );
			}
			return u.toString();
		} catch ( e ) {
			return base;
		}
	}

	function post( action, fields ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( '_wpnonce', cfg.nonce || '' );
		Object.keys( fields ).forEach( function ( k ) {
			body.append( k, fields[ k ] == null ? '' : String( fields[ k ] ) );
		} );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
			keepalive: true
		} );
	}

	function setStatus( el, text, cls ) {
		if ( ! el ) {
			return;
		}
		el.textContent = text || '';
		el.className = el.className.replace( /\bis-(busy|ok|error)\b/g, '' ).trim() + ( cls ? ' is-' + cls : '' );
	}

	/* Row badge: an icon with the message as a tooltip (a long message must not
	   spill across the table). The full text also goes to the popover status. */
	function setBadge( el, text, cls ) {
		if ( ! el ) {
			return;
		}
		el.className = el.className.replace( /\bis-(busy|ok|error)\b/g, '' ).trim() + ( cls ? ' is-' + cls : '' );
		el.setAttribute( 'title', text || '' );
		el.setAttribute( 'aria-label', text || '' );
		el.hidden = ! cls;
	}

	var badgeTimers = new WeakMap();
	function report( opts, text, cls, badgeMode ) {
		setStatus( opts.status, text, cls );
		if ( ! opts.badge ) {
			return;
		}
		var t = badgeTimers.get( opts.badge );
		if ( t ) {
			window.clearTimeout( t );
		}
		if ( badgeMode === 'none' ) {
			setBadge( opts.badge, '', null );
			return;
		}
		setBadge( opts.badge, text, cls );
		if ( badgeMode === 'brief' ) {
			badgeTimers.set( opts.badge, window.setTimeout( function () {
				setBadge( opts.badge, '', null );
			}, 3000 ) );
		}
	}

	/**
	 * Print with an explicit selection. Browser: open the page now (synchronously,
	 * so popup blockers allow it) and remember the choice. Bridge: AJAX in place.
	 */
	function doPrint( opts ) {
		var btn    = opts.button;

		if ( opts.printer === BROWSER ) {
			window.open( withParams( opts.browserUrl, opts ), '_blank', 'noopener' );
			report( opts, i18n.opened || 'Opened in a new tab.', 'ok', 'none' );
			post( cfg.defaultsAction || 'rkwc_print_defaults', { template_id: opts.template, printer: BROWSER } ).catch( function () {} );
			return;
		}

		if ( btn ) {
			btn.disabled = true;
		}
		report( opts, i18n.sending || 'Sending…', 'busy' );
		post( cfg.printAction || 'rkwc_print_now', {
			order_id: opts.order,
			refund_id: opts.refund || 0,
			template_id: opts.template,
			printer: opts.printer
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( j && j.success ) {
					report( opts, ( j.data && j.data.message ) || 'Sent.', 'ok', 'brief' );
				} else {
					report( opts, ( i18n.failed || 'Print failed:' ) + ' ' + ( ( j && j.data && j.data.message ) || '' ), 'error' );
				}
				// Order screen: show the new history entry, and follow it until the bridge confirms.
				if ( opts.logWrap && j && j.data && j.data.log ) {
					opts.logWrap.innerHTML = j.data.log;
					if ( j.success && j.data.pending ) {
						followStatus( opts.logWrap, 0, 5000 );
					}
				}
			} )
			.catch( function () {
				report( opts, i18n.network || 'Could not reach the site. Try again.', 'error' );
			} )
			.then( function () {
				if ( btn ) {
					btn.disabled = false;
				}
			} );
	}

	/*
	 * Bridge prints are "sent" until the bridge confirms them. Ask how they
	 * ended when the order opens and a few times after a print (never more:
	 * nothing polls in the background), and swap in the updated history.
	 */
	var STATUS_TRIES = 8;
	var following = new WeakMap();
	function followStatus( wrap, tries, delay ) {
		var t = following.get( wrap );
		if ( t ) {
			window.clearTimeout( t );
		}
		following.set( wrap, window.setTimeout( function () {
			following.delete( wrap );
			post( cfg.statusAction || 'rkwc_print_status', { order_id: wrap.getAttribute( 'data-order' ) } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( j ) {
					if ( ! j || ! j.success || ! j.data ) {
						return;
					}
					if ( j.data.changed && j.data.log ) {
						wrap.innerHTML = j.data.log;
					}
					if ( j.data.pending && tries + 1 < STATUS_TRIES ) {
						followStatus( wrap, tries + 1, 15000 );
					}
				} )
				.catch( function () {} );
		}, delay ) );
	}

	document.querySelectorAll( '[data-rkwc-log]' ).forEach( function ( wrap ) {
		if ( wrap.getAttribute( 'data-pending' ) === '1' ) {
			followStatus( wrap, 0, 0 );
		}
		// Reprint a print that didn't print: same receipt and printer, through the box's chooser.
		wrap.addEventListener( 'click', function ( ev ) {
			var btn = ev.target.closest( '[data-rkwc-reprint]' );
			if ( ! btn ) {
				return;
			}
			ev.preventDefault();
			var box     = wrap.closest( '.rkwc-mb' );
			var chooser = box ? box.querySelector( '[data-rkwc-chooser]' ) : null;
			btn.disabled = true;
			doPrint( {
				order: wrap.getAttribute( 'data-order' ),
				browserUrl: chooser ? chooser.getAttribute( 'data-browser-url' ) : '',
				template: btn.getAttribute( 'data-template' ),
				printer: btn.getAttribute( 'data-printer' ),
				refund: btn.getAttribute( 'data-refund' ) || '0',
				status: chooser ? chooser.querySelector( '.rkwc-chooser__status' ) : null,
				badge: null,
				button: btn,
				logWrap: wrap
			} );
		} );
	} );

	function chooserSelection( chooser ) {
		var t = chooser.querySelector( '[data-rkwc-template]' );
		var p = chooser.querySelector( '[data-rkwc-printer]' );
		var r = chooser.querySelector( '[data-rkwc-refund]' );
		return {
			template: t ? t.value : '',
			printer: p ? p.value : BROWSER,
			refund: r ? r.value : '0'
		};
	}

	function syncPreview( chooser ) {
		var a = chooser.querySelector( '[data-rkwc-preview]' );
		if ( ! a ) {
			return;
		}
		a.href = withParams( chooser.getAttribute( 'data-preview-url' ) || a.href, chooserSelection( chooser ) );
	}

	function stop( ev ) {
		ev.stopPropagation();
	}

	/* ── Choosers: meta box + every row popover ─────────────────────────── */
	document.querySelectorAll( '[data-rkwc-chooser]' ).forEach( function ( chooser ) {
		syncPreview( chooser );
		// Keep WooCommerce's delegated table handlers away from our controls.
		[ 'click', 'mousedown', 'mouseup', 'change' ].forEach( function ( type ) {
			chooser.addEventListener( type, stop );
		} );
		chooser.addEventListener( 'change', function () {
			syncPreview( chooser );
		} );
		var printBtn = chooser.querySelector( '[data-rkwc-print]' );
		if ( printBtn ) {
			printBtn.addEventListener( 'click', function ( ev ) {
				ev.preventDefault();
				var sel = chooserSelection( chooser );
				doPrint( {
					order: chooser.getAttribute( 'data-order' ),
					browserUrl: chooser.getAttribute( 'data-browser-url' ),
					template: sel.template,
					printer: sel.printer,
					refund: sel.refund,
					status: chooser.querySelector( '.rkwc-chooser__status' ),
					badge: ( chooser.closest( '[data-rkwc-row]' ) || chooser ).querySelector( '.rkwc-row__status' ),
					button: printBtn,
					logWrap: chooser.closest( '.rkwc-mb' ) ? chooser.closest( '.rkwc-mb' ).querySelector( '[data-rkwc-log]' ) : null
				} );
			} );
		}
	} );

	/* ── Order screen: quick Preview dialog ─────────────────────────────── */
	// order-preview.js + receipt-preview.js (and the hosted renderer) load on
	// the first click only, so the order screen itself stays as fast as before.
	var QP = cfg.quickPreview || {};
	var qpLoad = null;

	function loadScript( src ) {
		return new Promise( function ( resolve, reject ) {
			var s = document.createElement( 'script' );
			s.src = src;
			s.onload = resolve;
			s.onerror = reject;
			document.head.appendChild( s );
		} );
	}

	function loadQuickPreview() {
		if ( ! qpLoad ) {
			window.rkwcPreview = QP.config || {};
			window.rkwcOrderPreview = QP;
			qpLoad = ( QP.scripts || [] ).reduce( function ( chain, src ) {
				return chain.then( function () { return loadScript( src ); } );
			}, Promise.resolve() );
			qpLoad.catch( function () { qpLoad = null; } );
		}
		return qpLoad;
	}

	document.querySelectorAll( '[data-rkwc-quickpreview]' ).forEach( function ( btn ) {
		if ( ! QP.scripts ) {
			btn.hidden = true;
			return;
		}
		btn.addEventListener( 'click', function ( ev ) {
			ev.preventDefault();
			var chooser = btn.closest( '[data-rkwc-chooser]' );
			btn.disabled = true;
			loadQuickPreview().then( function () {
				// The box's "For:" choice: the order, or one of its refunds.
				window.RKWCOrderPreview.open( chooser.getAttribute( 'data-order' ), btn, chooserSelection( chooser ).refund );
			} ).catch( function () {
				setStatus( chooser.querySelector( '.rkwc-chooser__status' ), i18n.network || 'Could not reach the site. Try again.', 'error' );
			} ).then( function () {
				btn.disabled = false;
			} );
		} );
	} );

	/* ── Orders list rows ───────────────────────────────────────────────── */
	function closeMenus( except ) {
		document.querySelectorAll( '.rkwc-row__menu' ).forEach( function ( m ) {
			if ( m === except ) {
				return;
			}
			m.hidden = true;
			var t = m.parentNode.querySelector( '[data-rkwc-row-toggle]' );
			if ( t ) {
				t.setAttribute( 'aria-expanded', 'false' );
			}
		} );
	}

	document.querySelectorAll( '[data-rkwc-row]' ).forEach( function ( row ) {
		[ 'click', 'mousedown', 'mouseup' ].forEach( function ( type ) {
			row.addEventListener( type, stop );
		} );

		var printBtn = row.querySelector( '[data-rkwc-row-print]' );
		if ( printBtn ) {
			printBtn.addEventListener( 'click', function ( ev ) {
				ev.preventDefault();
				doPrint( {
					order: row.getAttribute( 'data-order' ),
					browserUrl: row.getAttribute( 'data-browser-url' ),
					template: row.getAttribute( 'data-template' ),
					printer: row.getAttribute( 'data-printer' ) || BROWSER,
					refund: '0',
					status: row.querySelector( '.rkwc-chooser__status' ),
					badge: row.querySelector( '.rkwc-row__status' ),
					button: printBtn
				} );
			} );
		}

		var toggle = row.querySelector( '[data-rkwc-row-toggle]' );
		var menu   = row.querySelector( '.rkwc-row__menu' );
		var badge  = row.querySelector( '.rkwc-row__status' );
		if ( badge && toggle ) {
			// Clicking the result icon opens the popover, where the message is readable.
			badge.addEventListener( 'click', function () {
				if ( menu && menu.hidden ) {
					toggle.click();
				}
			} );
		}
		if ( toggle && menu ) {
			toggle.addEventListener( 'click', function ( ev ) {
				ev.preventDefault();
				var opening = menu.hidden;
				closeMenus( opening ? menu : null );
				menu.hidden = ! opening;
				toggle.setAttribute( 'aria-expanded', opening ? 'true' : 'false' );
			} );
		}
	} );

	document.addEventListener( 'click', function () {
		closeMenus( null );
	} );
	document.addEventListener( 'keydown', function ( ev ) {
		if ( ev.key === 'Escape' ) {
			closeMenus( null );
		}
	} );
} )();
