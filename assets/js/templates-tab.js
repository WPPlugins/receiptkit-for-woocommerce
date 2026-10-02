/**
 * Settings page tabs (Print rules / Templates / Printers & bridges /
 * Settings; Connect / Settings before connecting) and the Templates
 * tab's preview workspace. Every switch fires a `rkwc:tab` event on document
 * ({ detail: { tab } }) so other scripts can start work lazily.
 *
 * Tabs: hash-based, no reload, remembered in localStorage (rkwc_settings_tab).
 * Deep links: #<tab> (e.g. #templates), or ?tab=<tab> where a hash can't go.
 * Workspace: starts the first time the Templates tab is shown. The selected
 * template and order are remembered for the session (sessionStorage).
 */
( function () {
	'use strict';

	var cfg  = window.rkwcTemplates || {};
	var i18n = cfg.i18n || {};

	// Closing a dismissible notice (WordPress's × button) or card (our own ×,
	// data-rkwc-close) is remembered for this user.
	document.addEventListener( 'click', function ( ev ) {
		var btn = ev.target && ev.target.closest ? ev.target.closest( '.notice-dismiss, [data-rkwc-close]' ) : null;
		var box = btn ? btn.closest( '[data-rkwc-dismiss]' ) : null;
		if ( ! box || ! cfg.dismissNonce ) {
			return;
		}
		if ( btn.hasAttribute( 'data-rkwc-close' ) ) {
			box.remove();
		}
		var body = new FormData();
		body.append( 'action', 'rkwc_dismiss_notice' );
		body.append( '_ajax_nonce', cfg.dismissNonce );
		body.append( 'notice', box.getAttribute( 'data-rkwc-dismiss' ) );
		fetch( window.ajaxurl || 'admin-ajax.php', { method: 'POST', credentials: 'same-origin', body: body } ).catch( function () {} );
	} );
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
			return activate( tabs[ 0 ].getAttribute( 'data-rkwc-tab' ), push );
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
		try {
			document.dispatchEvent( new CustomEvent( 'rkwc:tab', { detail: { tab: key } } ) );
		} catch ( e ) { /* old browser */ }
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
		var fromQuery = /[?&]tab=([a-z-]+)/.exec( window.location.search || '' );
		initial = fromQuery ? fromQuery[ 1 ] : '';
	}
	if ( ! initial ) {
		try {
			initial = localStorage.getItem( LS_KEY ) || '';
		} catch ( e ) { /* storage unavailable */ }
	}
	activate( initial || tabs[ 0 ].getAttribute( 'data-rkwc-tab' ), false );

	/* ── Templates tab: preview workspace ─────────────────────────────── */
	// Everything is set with textContent / DOM nodes. Previews render in the
	// browser through window.RKWCPreview (receipt-preview.js); an order's
	// data comes from this site's admin-ajax and is never sent to ReceiptKit.
	var ws = document.querySelector( '[data-rkwc-tplws]' );
	var P  = window.RKWCPreview;
	if ( ! ws || ! P ) {
		return;
	}

	var SEL_KEY   = 'rkwc_tplws_template';
	var ORDER_KEY = 'rkwc_tplws_order';
	var items     = Array.prototype.slice.call( ws.querySelectorAll( '[data-rkwc-tplitem]' ) );
	var select    = ws.querySelector( '[data-rkwc-tplws-select]' );
	var sources   = Array.prototype.slice.call( ws.querySelectorAll( '[data-rkwc-tplws-source]' ) );
	var orderBox  = ws.querySelector( '[data-rkwc-tplws-order]' );
	var findForm  = ws.querySelector( '[data-rkwc-tplws-find]' );
	var recentSel = ws.querySelector( '[data-rkwc-tplws-recent]' );
	var msg       = ws.querySelector( '[data-rkwc-tplws-msg]' );
	var preview   = ws.querySelector( '[data-rkwc-tplws-preview]' );
	var printBtn  = ws.querySelector( '[data-rkwc-tplws-print]' );
	var editBtn   = ws.querySelector( '[data-rkwc-tplws-edit]' );

	var state = { template: '', source: 'sample', order: null }; // order: { id, number }
	var drawSeq = 0;
	var currentUrl = null;
	var recentLoaded = false;
	var started = false;

	function t( key, fallback ) {
		return i18n[ key ] || fallback || key;
	}

	function fmt( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var seq  = 0;
		return String( str ).replace( /%(?:(\d+)\$)?([sd])/g, function ( m, pos ) {
			var v = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ seq++ ];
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

	function store( key, value ) {
		try {
			if ( value === null ) {
				window.sessionStorage.removeItem( key );
			} else {
				window.sessionStorage.setItem( key, value );
			}
		} catch ( e ) { /* storage unavailable */ }
	}

	function recall( key ) {
		try {
			return window.sessionStorage.getItem( key ) || '';
		} catch ( e ) {
			return '';
		}
	}

	function itemFor( id ) {
		for ( var i = 0; i < items.length; i++ ) {
			if ( items[ i ].getAttribute( 'data-template-id' ) === id ) {
				return items[ i ];
			}
		}
		return null;
	}

	function templateName() {
		var it = itemFor( state.template );
		return it ? it.getAttribute( 'data-template-name' ) || '' : '';
	}

	/* Actions under the preview follow the selection. */
	function syncActions() {
		var it = itemFor( state.template );
		var orderId = state.source === 'order' && state.order ? state.order.id : 0;
		printBtn.href = P.printUrl( state.template, orderId );
		editBtn.href = it ? it.getAttribute( 'data-edit-url' ) || '#' : '#';
	}

	function setPreview( children, busy ) {
		preview.textContent = '';
		children.forEach( function ( c ) {
			preview.appendChild( c );
		} );
		preview.classList.toggle( 'is-loading', !! busy );
		if ( busy ) {
			preview.setAttribute( 'aria-busy', 'true' );
		} else {
			preview.removeAttribute( 'aria-busy' );
		}
	}

	function skeleton() {
		var sk = node( 'div', 'rkwc-tplws__skeleton' );
		sk.setAttribute( 'aria-hidden', 'true' );
		for ( var i = 0; i < 6; i++ ) {
			sk.appendChild( node( 'span' ) );
		}
		return [ sk, node( 'p', 'screen-reader-text', t( 'rendering', 'Rendering…' ) ) ];
	}

	function failure( detail ) {
		var box  = node( 'div', 'rkwc-tplws__fail' );
		box.appendChild( node( 'p', '', t( 'renderError', 'The preview could not be drawn. You can still open the print page.' ) ) );
		if ( detail ) {
			box.appendChild( node( 'p', 'description', detail ) );
		}
		var link = node( 'a', 'button', printBtn.textContent );
		link.href = printBtn.href;
		link.target = '_blank';
		link.rel = 'noopener';
		box.appendChild( link );
		return [ box ];
	}

	function releaseUrl() {
		if ( currentUrl ) {
			URL.revokeObjectURL( currentUrl );
			currentUrl = null;
		}
	}

	/* Draw the selected template with sample data or the chosen order. */
	function draw() {
		syncActions();
		if ( ! state.template ) {
			return;
		}
		if ( state.source === 'order' && ! state.order ) {
			releaseUrl();
			// A way back for someone who forgot the Sample data / An order switch.
			var back = node( 'button', 'button-link rkwc-tplws__to-sample', t( 'viewSample', 'View with sample data' ) );
			back.type = 'button';
			back.addEventListener( 'click', function () { setSource( 'sample' ); } );
			setPreview( [ node( 'p', 'rkwc-tplws__hint', t( 'pickOrder', 'Choose an order to preview it.' ) ), back ] );
			return;
		}
		var seq  = ++drawSeq;
		var tid  = state.template;
		var name = templateName();
		setPreview( skeleton(), true );
		var dataP = state.source === 'order'
			? P.orderData( state.order.id ).then( function ( d ) { return { data: d.data, sample: false, number: d.number }; } )
			: Promise.resolve( { data: P.sampleFor( name ), sample: true, ownSample: true } );
		dataP.then( function ( src ) {
			return P.render( tid, src.data, { sample: src.sample, ownSample: src.ownSample } ).then( function ( out ) {
				out.number = src.number;
				return out;
			} );
		} ).then( function ( out ) {
			if ( seq !== drawSeq ) {
				URL.revokeObjectURL( out.url );
				return;
			}
			releaseUrl();
			currentUrl = out.url;
			var img = node( 'img', 'rkwc-tplws__img' );
			img.src = out.url;
			img.alt = out.number ? fmt( t( 'altOrder', '%1$s with order #%2$s' ), name, out.number ) : fmt( t( 'altSample', '%s with sample data' ), name );
			var paper = node( 'div', 'rkwc-tplws__paper' );
			paper.appendChild( img );
			setPreview( [ paper ] );
		} ).catch( function ( e ) {
			if ( seq === drawSeq ) {
				releaseUrl();
				setPreview( failure( e && e.message ) );
			}
		} );
	}

	/* ── Template selection (list, or the select on narrow screens) ── */
	function selectTemplate( id, focusItem ) {
		if ( ! itemFor( id ) ) {
			return;
		}
		state.template = id;
		store( SEL_KEY, id );
		items.forEach( function ( it ) {
			var on = it.getAttribute( 'data-template-id' ) === id;
			it.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			it.classList.toggle( 'is-selected', on );
			if ( on && focusItem ) {
				it.focus();
			}
		} );
		select.value = id;
		draw();
	}

	items.forEach( function ( it, i ) {
		it.addEventListener( 'click', function () {
			selectTemplate( it.getAttribute( 'data-template-id' ), false );
		} );
		it.addEventListener( 'keydown', function ( ev ) {
			var step = { ArrowDown: 1, ArrowUp: -1 }[ ev.key ];
			if ( step ) {
				ev.preventDefault();
				var to = items[ ( i + step + items.length ) % items.length ];
				selectTemplate( to.getAttribute( 'data-template-id' ), true );
			}
		} );
	} );
	select.addEventListener( 'change', function () {
		selectTemplate( select.value, false );
	} );

	/* ── Show with: Sample data / An order ── */
	function setMsg( text, isError ) {
		msg.textContent = text || '';
		msg.classList.toggle( 'is-error', !! isError );
	}

	function loadRecent() {
		if ( recentLoaded ) {
			return;
		}
		recentLoaded = true;
		recentSel.disabled = true;
		setMsg( t( 'loading', 'Loading…' ) );
		P.recentOrders().then( function ( orders ) {
			setMsg( orders.length ? '' : t( 'noOrders', 'No recent orders found.' ) );
			orders.forEach( function ( o ) {
				var opt = node( 'option', '', [ '#' + o.number, o.date, o.total ].filter( Boolean ).join( ' · ' ) );
				opt.value = String( o.id );
				opt.setAttribute( 'data-number', String( o.number ) );
				recentSel.appendChild( opt );
			} );
			if ( state.order ) {
				recentSel.value = String( state.order.id );
			}
		} ).catch( function ( e ) {
			recentLoaded = false;
			setMsg( t( 'error', 'Error:' ) + ' ' + e.message, true );
		} ).then( function () {
			recentSel.disabled = false;
		} );
	}

	function setSource( src ) {
		state.source = src === 'order' ? 'order' : 'sample';
		sources.forEach( function ( r ) {
			r.checked = r.value === state.source;
		} );
		orderBox.hidden = state.source !== 'order';
		if ( state.source === 'order' ) {
			loadRecent();
		}
		draw();
	}

	function chooseOrder( o ) {
		state.order = { id: parseInt( o.id, 10 ), number: String( o.number ) };
		store( ORDER_KEY, JSON.stringify( state.order ) );
		if ( recentSel.querySelector( 'option[value="' + state.order.id + '"]' ) ) {
			recentSel.value = String( state.order.id );
		} else {
			recentSel.value = '';
		}
		setMsg( fmt( t( 'orderN', 'Order #%s' ), state.order.number ) );
		draw();
	}

	sources.forEach( function ( r ) {
		r.addEventListener( 'change', function () {
			if ( r.checked ) {
				setSource( r.value );
			}
		} );
	} );

	recentSel.addEventListener( 'change', function () {
		var opt = recentSel.options[ recentSel.selectedIndex ];
		if ( recentSel.value && opt ) {
			chooseOrder( { id: recentSel.value, number: opt.getAttribute( 'data-number' ) } );
		}
	} );

	findForm.addEventListener( 'submit', function ( ev ) {
		ev.preventDefault();
		var input  = findForm.querySelector( 'input' );
		var btn    = findForm.querySelector( 'button' );
		var number = input.value.trim();
		input.removeAttribute( 'aria-invalid' );
		if ( ! number ) {
			input.setAttribute( 'aria-invalid', 'true' );
			setMsg( t( 'enterNumber', 'Enter an order number.' ), true );
			return;
		}
		btn.disabled = true;
		setMsg( t( 'loading', 'Loading…' ) );
		P.findOrder( number ).then( function ( o ) {
			input.value = '';
			chooseOrder( o );
		} ).catch( function ( e ) {
			input.setAttribute( 'aria-invalid', 'true' );
			setMsg( e.message, true );
		} ).then( function () {
			btn.disabled = false;
		} );
	} );

	/* ── Start: first time the tab is shown ── */
	function start() {
		if ( started ) {
			return;
		}
		started = true;
		try {
			var saved = JSON.parse( recall( ORDER_KEY ) || 'null' );
			if ( saved && saved.id ) {
				state.order = { id: parseInt( saved.id, 10 ), number: String( saved.number || saved.id ) };
			}
		} catch ( e ) { /* ignore */ }
		var first = recall( SEL_KEY );
		if ( ! itemFor( first ) ) {
			first = itemFor( cfg.defaultTemplate || '' ) ? cfg.defaultTemplate : items[ 0 ].getAttribute( 'data-template-id' );
		}
		selectTemplate( first, false );
		if ( state.order ) {
			setMsg( fmt( t( 'orderN', 'Order #%s' ), state.order.number ) );
		}
		renderThumbs();
	}

	/* Small thumbnails in the list: sample renders, two at a time, after the main preview. */
	function renderThumbs() {
		var queue = items.slice();
		function next() {
			var it = queue.shift();
			if ( ! it ) {
				return Promise.resolve();
			}
			var id    = it.getAttribute( 'data-template-id' );
			var thumb = it.querySelector( '.rkwc-tplitem__thumb' );
			// The template's own sample values first (as in the designer).
			return P.render( id, P.sampleFor( it.getAttribute( 'data-template-name' ) ), { sample: true, ownSample: true } ).then( function ( out ) {
				var img = node( 'img' );
				img.alt = '';
				img.src = out.url;
				img.addEventListener( 'load', function () { URL.revokeObjectURL( out.url ); } );
				thumb.appendChild( img );
				thumb.classList.add( 'is-ready' );
			}, function () {
				thumb.classList.add( 'is-error' );
			} ).then( next );
		}
		return Promise.all( [ next(), next() ] );
	}

	listeners.push( function ( key ) {
		if ( key === 'templates' ) {
			start();
		}
	} );
	var tplPanel = document.getElementById( 'rkwc-tab-templates' );
	if ( tplPanel && ! tplPanel.hidden ) {
		start();
	}

	/* ── "Update previews from my store": pick the templates ─────────────── */
	// The button first lists the account's WooCommerce templates (pre-checked:
	// the ones still showing made-up starter examples, or already the store's)
	// and only the checked ones are updated. Templates with preview data the
	// merchant chose stay as they are unless ticked.
	var openBtn = document.querySelector( '[data-rkwc-previews-open]' );
	var pickPanel = document.querySelector( '[data-rkwc-previews-panel]' );
	if ( openBtn && pickPanel && cfg.previewsAction ) {
		var pickForm = openBtn.form;
		openBtn.addEventListener( 'click', function ( ev ) {
			ev.preventDefault();
			openBtn.disabled = true;
			pickPanel.hidden = false;
			pickPanel.textContent = i18n.pickLoading || '';
			var body = new FormData();
			body.append( 'action', cfg.previewsAction );
			body.append( '_ajax_nonce', cfg.previewsNonce );
			fetch( window.ajaxurl || ( cfg.ajaxUrl || 'admin-ajax.php' ), { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( j ) {
					if ( ! j || ! j.success ) {
						throw new Error( ( j && j.data && j.data.message ) || '' );
					}
					renderPicker( j.data.templates || [] );
				} )
				.catch( function ( err ) {
					pickPanel.textContent = ( i18n.error || '' ) + ' ' + ( err && err.message ? err.message : '' );
					openBtn.disabled = false;
				} );
		} );

		var renderPicker = function ( list ) {
			pickPanel.textContent = '';
			if ( ! list.length ) {
				pickPanel.textContent = i18n.pickNone || '';
				openBtn.disabled = false;
				return;
			}
			var marker = document.createElement( 'input' );
			marker.type = 'hidden';
			marker.name = 'rkwc_picker';
			marker.value = '1';
			pickPanel.appendChild( marker );

			var boxes = document.createElement( 'div' );
			boxes.className = 'rkwc-previews-pick__list';
			list.forEach( function ( t ) {
				var label = document.createElement( 'label' );
				var box = document.createElement( 'input' );
				box.type = 'checkbox';
				box.name = 'template_ids[]';
				box.value = t.id;
				box.checked = !! t.suggested;
				label.appendChild( box );
				label.appendChild( document.createTextNode( ' ' + t.name ) );
				boxes.appendChild( label );
			} );
			pickPanel.appendChild( boxes );

			var hint = document.createElement( 'p' );
			hint.className = 'description';
			hint.textContent = i18n.pickHint || '';
			pickPanel.appendChild( hint );

			var actions = document.createElement( 'p' );
			actions.className = 'rkwc-previews-pick__actions';
			var all = document.createElement( 'button' );
			all.type = 'button';
			all.className = 'button-link';
			all.textContent = i18n.pickAll || '';
			var none = document.createElement( 'button' );
			none.type = 'button';
			none.className = 'button-link';
			none.textContent = i18n.pickClear || '';
			var submit = document.createElement( 'button' );
			submit.type = 'submit';
			submit.className = 'button button-primary';
			submit.textContent = i18n.pickSubmit || '';
			var cancel = document.createElement( 'button' );
			cancel.type = 'button';
			cancel.className = 'button-link';
			cancel.textContent = i18n.pickCancel || '';
			var checks = function () { return boxes.querySelectorAll( 'input[type=checkbox]' ); };
			var sync = function () {
				submit.disabled = ! Array.prototype.some.call( checks(), function ( b ) { return b.checked; } );
			};
			all.addEventListener( 'click', function () { checks().forEach( function ( b ) { b.checked = true; } ); sync(); } );
			none.addEventListener( 'click', function () { checks().forEach( function ( b ) { b.checked = false; } ); sync(); } );
			boxes.addEventListener( 'change', sync );
			cancel.addEventListener( 'click', function () {
				pickPanel.hidden = true;
				pickPanel.textContent = '';
				openBtn.disabled = false;
			} );
			[ submit, all, none, cancel ].forEach( function ( el ) {
				actions.appendChild( el );
				actions.appendChild( document.createTextNode( ' ' ) );
			} );
			pickPanel.appendChild( actions );
			sync();
			if ( pickForm ) {
				pickForm.addEventListener( 'submit', function () { submit.disabled = true; } );
			}
		};
	}
} )();
