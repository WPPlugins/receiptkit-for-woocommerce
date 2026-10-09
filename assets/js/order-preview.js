/**
 * Order screen: the ReceiptKit box's Preview dialog (window.RKWCOrderPreview).
 *
 * Loaded by order-ui.js on the first click of Preview, after
 * receipt-preview.js. Shows THIS order (or the refund picked in the box's
 * "For:") drawn with a template (a select, defaulting like the Templates tab;
 * a refund starts on the refund rule's template), rendered in the browser;
 * the order is never sent to ReceiptKit to draw it. Print… opens the print
 * page for this order (or refund) and template.
 *
 * Accessible dialog: focus moves in, Tab stays inside, Esc and the backdrop
 * close it, and focus returns to the button that opened it. DOM is built with
 * createElement / textContent only.
 */
( function () {
	'use strict';

	var cfg  = window.rkwcOrderPreview || {};
	var i18n = cfg.i18n || {};
	var P    = window.RKWCPreview;
	var SEL_KEY = 'rkwc_tplws_template'; // shared with the Templates tab

	var overlay, dialog, title, select, box, printLink, closeBtn;
	var opener   = null;
	var orderId  = 0;
	var refundId = 0; // a refund on the order (the box's "For:" choice), else 0
	var seq      = 0;
	var imgUrl   = null;

	function t( key, fallback ) {
		return i18n[ key ] || fallback || key;
	}

	function fmt( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var n    = 0;
		return String( str ).replace( /%(?:(\d+)\$)?([sd])/g, function ( m, pos ) {
			var v = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ n++ ];
			return v === undefined ? '' : String( v );
		} );
	}

	function node( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( text !== undefined ) {
			n.textContent = text;
		}
		return n;
	}

	function templates() {
		return Array.isArray( cfg.templates ) ? cfg.templates : [];
	}

	function nameOf( id ) {
		var list = templates();
		for ( var i = 0; i < list.length; i++ ) {
			if ( String( list[ i ].id ) === id ) {
				return String( list[ i ].name );
			}
		}
		return '';
	}

	function build() {
		overlay = node( 'div', 'rkwc-op-overlay' );
		overlay.hidden = true;
		dialog = node( 'div', 'rkwc-op' );
		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'aria-modal', 'true' );
		dialog.setAttribute( 'aria-labelledby', 'rkwc-op-title' );

		var head = node( 'div', 'rkwc-op__head' );
		title = node( 'h2', 'rkwc-op__title' );
		title.id = 'rkwc-op-title';
		var x = node( 'button', 'rkwc-op__x', '✕' );
		x.type = 'button';
		x.setAttribute( 'aria-label', t( 'close', 'Close' ) );
		x.addEventListener( 'click', close );
		head.appendChild( title );
		head.appendChild( x );

		var body = node( 'div', 'rkwc-op__body' );
		var row  = node( 'div', 'rkwc-op__row' );
		var lab  = node( 'label', '', t( 'template', 'Template' ) );
		lab.setAttribute( 'for', 'rkwc-op-template' );
		select = node( 'select' );
		select.id = 'rkwc-op-template';
		templates().forEach( function ( tpl ) {
			var o = node( 'option', '', String( tpl.name ) );
			o.value = String( tpl.id );
			select.appendChild( o );
		} );
		select.addEventListener( 'change', function () {
			try {
				window.sessionStorage.setItem( SEL_KEY, select.value );
			} catch ( e ) { /* storage unavailable */ }
			draw();
		} );
		row.appendChild( lab );
		row.appendChild( select );
		box = node( 'div', 'rkwc-op__preview' );
		box.setAttribute( 'aria-live', 'polite' );
		body.appendChild( row );
		body.appendChild( box );
		body.appendChild( node( 'p', 'description rkwc-op__privacy', t( 'privacy' ) ) );

		var foot = node( 'div', 'rkwc-op__foot' );
		printLink = node( 'a', 'button button-primary', t( 'print', 'Print…' ) );
		printLink.target = '_blank';
		printLink.rel = 'noopener';
		closeBtn = node( 'button', 'button', t( 'close', 'Close' ) );
		closeBtn.type = 'button';
		closeBtn.addEventListener( 'click', close );
		foot.appendChild( closeBtn );
		foot.appendChild( printLink );

		dialog.appendChild( head );
		dialog.appendChild( body );
		dialog.appendChild( foot );
		overlay.appendChild( dialog );
		document.body.appendChild( overlay );

		overlay.addEventListener( 'mousedown', function ( ev ) {
			if ( ev.target === overlay ) {
				close();
			}
		} );
		overlay.addEventListener( 'keydown', function ( ev ) {
			if ( ev.key === 'Escape' ) {
				ev.preventDefault();
				close();
			} else if ( ev.key === 'Tab' ) {
				var f = Array.prototype.filter.call(
					dialog.querySelectorAll( 'button, a[href], select, [tabindex]:not([tabindex="-1"])' ),
					function ( el ) { return ! el.disabled && el.offsetParent !== null; }
				);
				if ( ! f.length ) {
					return;
				}
				if ( ev.shiftKey && document.activeElement === f[ 0 ] ) {
					ev.preventDefault();
					f[ f.length - 1 ].focus();
				} else if ( ! ev.shiftKey && document.activeElement === f[ f.length - 1 ] ) {
					ev.preventDefault();
					f[ 0 ].focus();
				}
			}
		} );
	}

	function release() {
		if ( imgUrl ) {
			URL.revokeObjectURL( imgUrl );
			imgUrl = null;
		}
	}

	function show( children, busy ) {
		box.textContent = '';
		children.forEach( function ( c ) { box.appendChild( c ); } );
		box.classList.toggle( 'is-loading', !! busy );
		if ( busy ) {
			box.setAttribute( 'aria-busy', 'true' );
		} else {
			box.removeAttribute( 'aria-busy' );
		}
	}

	function draw() {
		var tid = select.value;
		var my  = ++seq;
		printLink.href = P.printUrl( tid, orderId, refundId );
		var sk = node( 'div', 'rkwc-op__skeleton' );
		sk.setAttribute( 'aria-hidden', 'true' );
		for ( var i = 0; i < 6; i++ ) {
			sk.appendChild( node( 'span' ) );
		}
		show( [ sk, node( 'p', 'screen-reader-text', t( 'rendering', 'Rendering…' ) ) ], true );
		P.orderData( orderId, refundId ).then( function ( d ) {
			return P.render( tid, d.data, { sample: false } ).then( function ( out ) {
				out.number = d.number;
				return out;
			} );
		} ).then( function ( out ) {
			if ( my !== seq ) {
				URL.revokeObjectURL( out.url );
				return;
			}
			release();
			imgUrl = out.url;
			var img = node( 'img', 'rkwc-op__img' );
			img.src = out.url;
			img.alt = fmt( t( 'alt', '%1$s with order #%2$s' ), nameOf( tid ), out.number );
			var paper = node( 'div', 'rkwc-op__paper' );
			paper.appendChild( img );
			show( [ paper ] );
		} ).catch( function ( e ) {
			if ( my !== seq ) {
				return;
			}
			release();
			var fail = node( 'div', 'rkwc-op__fail' );
			fail.appendChild( node( 'p', '', t( 'renderError' ) ) );
			if ( e && e.message ) {
				fail.appendChild( node( 'p', 'description', e.message ) );
			}
			var a = node( 'a', 'button', t( 'print', 'Print…' ) );
			a.href = printLink.href;
			a.target = '_blank';
			a.rel = 'noopener';
			fail.appendChild( a );
			show( [ fail ] );
		} );
	}

	function heading( number ) {
		return refundId
			? fmt( t( 'titleRefund', 'Refund #%2$s for order #%1$s' ), number, String( refundId ) )
			: fmt( t( 'title', 'Receipt preview: order #%s' ), number );
	}

	/**
	 * @param {string|number} id     Order id.
	 * @param {Element}       [from] The button that opened it (focus returns there).
	 * @param {string|number} [refund] A refund on the order to preview instead ("0"/empty: the order).
	 */
	function open( id, from, refund ) {
		if ( ! P || ! templates().length ) {
			return;
		}
		if ( ! overlay ) {
			build();
		}
		orderId  = parseInt( id, 10 ) || 0;
		refundId = parseInt( refund, 10 ) || 0;
		opener   = from || document.activeElement;
		var saved = '';
		try {
			saved = window.sessionStorage.getItem( SEL_KEY ) || '';
		} catch ( e ) { /* storage unavailable */ }
		// A refund starts on the refund rule's template when there is one.
		var refundTpl = refundId ? String( cfg.defaultRefundTemplate || '' ) : '';
		select.value = nameOf( refundTpl ) ? refundTpl : ( nameOf( saved ) ? saved : ( nameOf( String( cfg.defaultTemplate || '' ) ) ? String( cfg.defaultTemplate ) : String( templates()[ 0 ].id ) ) );
		title.textContent = heading( String( orderId ) );
		overlay.hidden = false;
		document.body.classList.add( 'rkwc-op-open' );
		select.focus();
		draw();
		P.orderData( orderId, refundId ).then( function ( d ) {
			title.textContent = heading( d.number );
		} ).catch( function () {} );
	}

	function close() {
		if ( ! overlay || overlay.hidden ) {
			return;
		}
		seq++;
		overlay.hidden = true;
		document.body.classList.remove( 'rkwc-op-open' );
		release();
		box.textContent = '';
		if ( opener && document.body.contains( opener ) ) {
			opener.focus();
		}
		opener = null;
	}

	window.RKWCOrderPreview = { open: open, close: close };
} )();
