/**
 * Store sample orders: the settings page's Sample orders tab — a strip with
 * the on/off switch, status and delete, and (when on) the review UI below it.
 * Nothing is fetched until the tab is first shown.
 *
 * Review UI: starts from the orders already on ReceiptKit (ticked) or,
 * the first time, suggested orders; a "Selected orders" tab and a "Browse
 * your orders" tab (find by number, filters, paged table); add/replace;
 * previews each order exactly as it would be sent (the server builds the data
 * with the same code that sends it) and sends ONLY on "Send to ReceiptKit".
 *
 * Everything the user sees is set with textContent / DOM nodes, never HTML
 * strings. Visible text comes from rkwcSamples.i18n (translated in PHP).
 */
( function () {
	'use strict';

	var cfg  = window.rkwcSamples || {};
	var i18n = cfg.i18n || {};
	var MAX  = parseInt( cfg.max, 10 ) || 5;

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

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				if ( k === 'text' ) {
					node.textContent = attrs[ k ];
				} else if ( k === 'className' ) {
					node.className = attrs[ k ];
				} else if ( attrs[ k ] === true ) {
					node.setAttribute( k, '' );
				} else if ( attrs[ k ] !== false && attrs[ k ] !== null && attrs[ k ] !== undefined ) {
					node.setAttribute( k, attrs[ k ] );
				}
			} );
		}
		( children || [] ).forEach( function ( c ) {
			if ( c ) {
				node.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
			}
		} );
		return node;
	}

	function post( action, fields ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( '_ajax_nonce', cfg.nonce );
		Object.keys( fields || {} ).forEach( function ( k ) {
			var v = fields[ k ];
			if ( Array.isArray( v ) ) {
				v.forEach( function ( x ) { body.append( k + '[]', x ); } );
			} else if ( typeof v === 'boolean' ) {
				body.append( k, v ? '1' : '0' );
			} else if ( v !== undefined && v !== null ) {
				body.append( k, v );
			}
		} );
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json().catch( function () {
					throw new Error( t( 'unknown', 'Unknown error.' ) );
				} );
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || t( 'unknown', 'Unknown error.' ) );
				}
				return json.data;
			} );
	}

	/* ══════════════════════ Strip (switch, status, delete) ══════════ */

	/**
	 * @param {Element}  card     The strip.
	 * @param {Function} onToggle Called with true/false when the switch changes.
	 */
	function initCard( card, onToggle ) {
		var status  = card.querySelector( '[data-rkwc-samples-status]' );
		var delBtn  = card.querySelector( '[data-rkwc-samples-delete]' );
		var msg     = card.querySelector( '[data-rkwc-samples-card-msg]' );
		var offInfo = card.querySelector( '[data-rkwc-samples-offinfo]' );
		var loaded  = false;
		var msgTimer = null;

		function flash( text ) {
			clearTimeout( msgTimer );
			msg.textContent = text;
			msgTimer = setTimeout( function () { msg.textContent = ''; }, 2500 );
		}

		function hideNew() {
			Array.prototype.forEach.call( document.querySelectorAll( '[data-rkwc-samples-new]' ), function ( n ) {
				n.parentNode.removeChild( n );
			} );
			var dismiss = card.querySelector( '[data-rkwc-samples-dismiss]' );
			if ( dismiss ) {
				dismiss.parentNode.removeChild( dismiss );
			}
		}

		function showStatus( data ) {
			status.textContent = data.text || '';
			delBtn.hidden = ! data.count;
			card.classList.toggle( 'has-samples', !! data.count );
		}
		// After a Send, the review UI reports what ReceiptKit now holds.
		document.addEventListener( 'rkwc:samples-status', function ( ev ) {
			if ( ev.detail ) {
				showStatus( ev.detail );
			}
		} );

		function loadStatus() {
			if ( loaded || card.offsetParent === null ) {
				return;
			}
			loaded = true;
			status.textContent = t( 'checking', 'Checking ReceiptKit…' );
			post( 'rkwc_samples_status' ).then( showStatus ).catch( function ( e ) {
				status.textContent = t( 'error', 'Error:' ) + ' ' + e.message;
				card.classList.add( 'has-samples' );
			} );
		}

		Array.prototype.forEach.call( card.querySelectorAll( '[data-rkwc-samples-setting]' ), function ( box ) {
			box.addEventListener( 'change', function () {
				var key    = box.getAttribute( 'data-rkwc-samples-setting' );
				var fields = {};
				fields[ key ] = box.checked;
				if ( key === 'enabled' ) {
					offInfo.hidden = box.checked;
					card.classList.toggle( 'is-on', box.checked );
					hideNew();
					onToggle( box.checked );
				}
				msg.textContent = '';
				box.disabled = true;
				post( 'rkwc_samples_settings', fields ).then( function () {
					flash( t( 'saved', 'Saved' ) );
				} ).catch( function ( e ) {
					clearTimeout( msgTimer );
					msg.textContent = t( 'error', 'Error:' ) + ' ' + e.message;
				} ).then( function () {
					box.disabled = false;
				} );
			} );
		} );

		var dismiss = card.querySelector( '[data-rkwc-samples-dismiss]' );
		if ( dismiss ) {
			dismiss.addEventListener( 'click', function () {
				hideNew();
				post( 'rkwc_samples_settings', { new_seen: true } ).catch( function () {} );
			} );
		}

		delBtn.addEventListener( 'click', function () {
			if ( ! window.confirm( t( 'deleteConfirm' ) ) ) {
				return;
			}
			var before = status.textContent;
			delBtn.disabled = true;
			status.textContent = t( 'deleting', 'Deleting…' );
			post( 'rkwc_samples_delete' ).then( function ( data ) {
				// "Deleted 5 sample orders from ReceiptKit." says it all.
				showStatus( { count: 0, text: data.message || data.text || '' } );
				card.classList.add( 'has-samples' );
			} ).catch( function ( e ) {
				status.textContent = before + ' ' + t( 'error', 'Error:' ) + ' ' + e.message;
			} ).then( function () {
				delBtn.disabled = false;
			} );
		} );

		return loadStatus;
	}

	/* ══════════════════════ Review screen ══════════════════════════ */

	function initReview( root ) {
		var list       = root.querySelector( '[data-rkwc-samples-list]' );
		var countEls   = root.querySelectorAll( '[data-rkwc-samples-count]' );
		var sendBtn    = root.querySelector( '[data-rkwc-samples-send]' );
		var sendLabel  = sendBtn.textContent;
		var result     = root.querySelector( '[data-rkwc-samples-result]' );
		var statusEl   = root.querySelector( '[data-rkwc-samples-replacing]' );
		var doneEl     = root.querySelector( '[data-rkwc-samples-done]' );
		var numForm    = root.querySelector( '[data-rkwc-samples-bynumber]' );
		var numMsg     = root.querySelector( '[data-rkwc-samples-bynumber-msg]' );
		var browseBody = root.querySelector( '[data-rkwc-samples-browse-body]' );
		var shipSelect = root.querySelector( '[data-rkwc-samples-filter="shipping"]' );
		var replaceDlg = root.querySelector( '[data-rkwc-samples-replace]' );
		var tabs       = Array.prototype.slice.call( root.querySelectorAll( '[data-rkwc-samples-tab]' ) );
		var selTab     = root.querySelector( '[data-rkwc-samples-tab="selected"]' );
		var suggestDesc = root.querySelector( '[data-rkwc-samples-suggested-desc]' );
		var currentBox = root.querySelector( '[data-rkwc-samples-current]' );
		var currentTxt = root.querySelector( '[data-rkwc-samples-current-text]' );
		var startOver  = root.querySelector( '[data-rkwc-samples-startover]' );
		var missingEl  = root.querySelector( '[data-rkwc-samples-missing]' );

		var hide = {
			customer: !! cfg.hideCustomer,
			notes: !! cfg.hideNotes,
		};
		/** @type {Array<{order:Object, label:string, include:boolean, preview:Object|null}>} */
		var picks = [];
		var browsePage = 1;
		var browseLoaded = false;
		var sending = false;
		var storeHasOrders = false;
		var replaceReturnFocus = null;

		function includedCount() {
			return picks.filter( function ( p ) { return p.include; } ).length;
		}

		function findPick( id ) {
			for ( var i = 0; i < picks.length; i++ ) {
				if ( picks[ i ].order.id === id ) {
					return picks[ i ];
				}
			}
			return null;
		}

		function spinnerText( text ) {
			return el( 'p', { className: 'rkwc-samples-loading' }, [ el( 'span', { className: 'spinner is-active' } ), text ] );
		}

		function notice( type, children ) {
			return el( 'div', { className: 'notice notice-' + type + ' inline rkwc-samples-notice' }, [ el( 'p', null, children ) ] );
		}

		function tagChips( o, extraClass ) {
			var tags = [];
			if ( o.hasNote ) {
				tags.push( t( 'tagNote', 'note' ) );
			}
			if ( o.hasExtra ) {
				tags.push( t( 'tagExtra', 'extra fields' ) );
			}
			if ( o.refunded ) {
				tags.push( t( 'tagRefund', 'refund' ) );
			}
			return tags.map( function ( tag ) {
				return el( 'span', { className: 'rkwc-chip rkwc-chip--neutral rkwc-samples-tag' + ( extraClass ? ' ' + extraClass : '' ), text: tag } );
			} );
		}

		/* ── Previews ── */

		function loadPreviews( targets ) {
			targets = targets || picks;
			if ( ! targets.length ) {
				return Promise.resolve();
			}
			targets.forEach( function ( p ) { p.preview = null; } );
			render();
			return post( 'rkwc_samples_preview', {
				ids: targets.map( function ( p ) { return p.order.id; } ),
				hideCustomer: hide.customer,
				hideNotes: hide.notes,
			} ).then( function ( data ) {
				( data.orders || [] ).forEach( function ( row ) {
					var p = findPick( row.id );
					if ( p ) {
						p.preview = row;
					}
				} );
				render();
			} ).catch( function ( e ) {
				targets.forEach( function ( p ) { p.preview = { error: e.message }; } );
				render();
			} );
		}

		/* ── Compact receipt-style summary of the exact data ── */

		function receipt( data, hiddenKeys ) {
			var hidden = {};
			( hiddenKeys || [] ).forEach( function ( k ) { hidden[ k ] = true; } );
			var box = el( 'div', { className: 'rkwc-samples-receipt' } );

			function val( key, text ) {
				return el( 'span', { className: hidden[ key ] ? 'rkwc-samples-ph' : '', title: hidden[ key ] ? t( 'hiddenTag', 'hidden' ) : null, text: text } );
			}
			function line( labelText, key, value, cls ) {
				if ( value === undefined || value === null || value === '' ) {
					return;
				}
				box.appendChild( el( 'div', { className: 'rkwc-samples-receipt__row' + ( cls ? ' ' + cls : '' ) }, [
					el( 'span', { className: 'rkwc-samples-receipt__k', text: labelText } ),
					val( key, String( value ) ),
				] ) );
			}
			function block( labelText, key, value ) {
				if ( ! value ) {
					return;
				}
				box.appendChild( el( 'div', { className: 'rkwc-samples-receipt__block' }, [
					el( 'div', { className: 'rkwc-samples-receipt__k', text: labelText } ),
					val( key, String( value ) ),
				] ) );
			}
			function rule() {
				box.appendChild( el( 'hr', { className: 'rkwc-samples-receipt__rule' } ) );
			}

			box.appendChild( el( 'div', { className: 'rkwc-samples-receipt__head' }, [
				el( 'div', { className: 'rkwc-samples-receipt__store', text: data.storeName || '' } ),
				el( 'div', { text: fmt( t( 'orderN', 'Order #%s' ), data.orderNumber || '' ) } ),
				data.orderDateTime ? el( 'div', { text: data.orderDateTime } ) : null,
				data.shippingMethod ? el( 'div', { className: 'rkwc-samples-receipt__method', text: data.shippingMethod } ) : null,
			] ) );
			rule();

			var items = Array.isArray( data.items ) ? data.items : [];
			if ( items.length ) {
				items.forEach( function ( it ) {
					box.appendChild( el( 'div', { className: 'rkwc-samples-receipt__row' }, [
						el( 'span', { text: ( it.qty || '1' ) + ' × ' + ( it.name || '' ) } ),
						val( 'items', it.total || '' ),
					] ) );
					if ( it.meta ) {
						box.appendChild( el( 'div', { className: 'rkwc-samples-receipt__meta' }, [ val( 'items', it.meta ) ] ) );
					}
				} );
				rule();
			}

			line( t( 'rSubtotal', 'Subtotal' ), 'subtotal', data.subtotal );
			line( t( 'rDiscount', 'Discount' ), 'discount', data.discount );
			line( t( 'rShipping', 'Shipping' ), 'shipping', data.shipping );
			line( t( 'rFees', 'Fees' ), 'fees', data.fees );
			line( t( 'rTax', 'Tax' ), 'tax', data.tax );
			line( t( 'rTotal', 'Total' ), 'total', data.total, 'rkwc-samples-receipt__total' );
			line( t( 'rPayment', 'Payment' ), 'paymentMethod', data.paymentMethod );

			var hasCustomer = data.customerName || data.customerEmail || data.customerPhone || data.shippingAddress || data.billingAddress;
			if ( hasCustomer ) {
				rule();
			}
			line( t( 'rCustomer', 'Customer' ), 'customerName', data.customerName );
			line( '', 'customerEmail', data.customerEmail );
			line( '', 'customerPhone', data.customerPhone );
			block( t( 'rShipTo', 'Ship to' ), 'shippingAddress', data.shippingAddress );
			block( t( 'rBillTo', 'Bill to' ), 'billingAddress', data.billingAddress );

			var metas = Array.isArray( data.metaFields ) ? data.metaFields : [];
			if ( data.customerNote || metas.length || data.refundAmount ) {
				rule();
			}
			block( t( 'rNote', 'Note' ), 'customerNote', data.customerNote );
			metas.forEach( function ( m ) {
				line( m.label || '', 'metaFields', m.value );
			} );
			line( t( 'rRefund', 'Refund' ), 'refundAmount', data.refundAmount );
			line( t( 'rReason', 'Reason' ), 'refundReason', data.refundReason );

			return el( 'div', { className: 'rkwc-samples-paper' }, [ box ] );
		}

		/* ── Receipt view: the chosen template rendered with the exact data sent ── */

		var templates  = Array.isArray( cfg.templates ) ? cfg.templates : [];
		var tplRow     = root.querySelector( '[data-rkwc-samples-tplrow]' );
		var tplSelect  = root.querySelector( '[data-rkwc-samples-template]' );
		var TPL_KEY    = 'rkwc_samples_template';
		var tplCache   = {};
		var rendererP  = null;
		var renderQ    = [];
		var renderBusy = false;
		var io = 'IntersectionObserver' in window ? new IntersectionObserver( function ( entries ) {
			entries.forEach( function ( en ) {
				if ( en.isIntersecting ) {
					io.unobserve( en.target );
					var p = findPick( parseInt( en.target.getAttribute( 'data-rkwc-render' ), 10 ) );
					if ( p ) {
						queueRender( p );
					}
				}
			} );
		}, { rootMargin: '200px 0px' } ) : null;

		if ( templates.length ) {
			templates.forEach( function ( tpl ) {
				tplSelect.appendChild( el( 'option', { value: String( tpl.id ), text: String( tpl.name ) } ) );
			} );
			var saved = '';
			try {
				saved = window.sessionStorage.getItem( TPL_KEY ) || '';
			} catch ( e ) { /* storage unavailable */ }
			var known = templates.some( function ( tpl ) { return String( tpl.id ) === saved; } );
			tplSelect.value = known ? saved : String( cfg.defaultTemplate || templates[ 0 ].id );
			tplRow.hidden = false;
			tplSelect.addEventListener( 'change', function () {
				try {
					window.sessionStorage.setItem( TPL_KEY, tplSelect.value );
				} catch ( e ) { /* storage unavailable */ }
				picks.forEach( refreshBody );
			} );
		}

		/** The hosted renderer, loaded once by the page; rejects if it never arrives. */
		function renderer() {
			if ( window.RKWCPreview ) {
				return window.RKWCPreview.renderer();
			}
			if ( ! rendererP ) {
				rendererP = new Promise( function ( resolve, reject ) {
					var tries = 0;
					( function check() {
						var rk = window.ReceiptKitBrowserPrint;
						if ( rk && typeof rk.render === 'function' ) {
							resolve( rk );
						} else if ( ++tries > 80 ) {
							reject( new Error( 'renderer' ) );
						} else {
							setTimeout( check, 150 );
						}
					} )();
				} );
			}
			return rendererP;
		}

		/** A template's JSON, through the Templates tab's cached endpoint. */
		function templateJson( id ) {
			if ( window.RKWCPreview ) {
				return window.RKWCPreview.templateJson( id );
			}
			if ( ! tplCache[ id ] ) {
				var body = new FormData();
				body.append( 'action', cfg.templateAction || 'rkwc_get_template' );
				body.append( '_wpnonce', cfg.templateNonce || '' );
				body.append( 'template_id', id );
				tplCache[ id ] = fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( j ) {
						if ( j && j.success && j.data && j.data.template ) {
							return j.data.template;
						}
						throw new Error( ( j && j.data && j.data.message ) || t( 'unknown', 'Unknown error.' ) );
					} );
				tplCache[ id ].catch( function () { delete tplCache[ id ]; } );
			}
			return tplCache[ id ];
		}

		function renderKey( p ) {
			if ( ! templates.length || ! p.preview || p.preview.error ) {
				return '';
			}
			return tplSelect.value + '|' + JSON.stringify( p.preview.data || {} );
		}

		function setRendered( p, r ) {
			if ( p.rendered && p.rendered.url ) {
				URL.revokeObjectURL( p.rendered.url );
			}
			p.rendered = r;
		}

		/** "receipt" unless the owner picked "data", or this render failed. */
		function viewOf( p ) {
			if ( ! templates.length || p.view === 'data' ) {
				return 'data';
			}
			var r = p.rendered;
			return r && r.error && r.key === renderKey( p ) ? 'data' : 'receipt';
		}

		function queueRender( p ) {
			if ( renderQ.indexOf( p ) === -1 ) {
				renderQ.push( p );
			}
			pumpRender();
		}

		// One render at a time: the renderer is CPU-bound.
		function pumpRender() {
			if ( renderBusy ) {
				return;
			}
			var p = renderQ.shift();
			if ( ! p ) {
				return;
			}
			var key = renderKey( p );
			if ( picks.indexOf( p ) === -1 || ! key || ( p.rendered && p.rendered.key === key ) ) {
				if ( picks.indexOf( p ) !== -1 ) {
					refreshBody( p );
				}
				pumpRender();
				return;
			}
			renderBusy = true;
			var data = p.preview.data || {};
			Promise.all( [ renderer(), templateJson( tplSelect.value ) ] ).then( function ( r ) {
				// Exactly the data that will be sent: no template defaults filled in.
				return r[ 0 ].render( { template: r[ 1 ], data: data, fontBaseUrl: cfg.fontBaseUrl } );
			} ).then( function ( out ) {
				// Shown as an <img> (never parsed into the page), so the SVG cannot run anything.
				var url = URL.createObjectURL( new Blob( [ out.svg ], { type: 'image/svg+xml' } ) );
				setRendered( p, { key: key, url: url } );
			}, function ( e ) {
				setRendered( p, { key: key, error: ( e && e.message ) || '' } );
			} ).then( function () {
				renderBusy = false;
				if ( picks.indexOf( p ) !== -1 ) {
					refreshBody( p );
				}
				pumpRender();
			} );
		}

		function dataView( p ) {
			var raw = el( 'details', { className: 'rkwc-samples-raw' }, [
				el( 'summary', { text: t( 'rawData', 'For developers: the exact data sent (raw JSON)' ) } ),
				el( 'pre', { dir: 'ltr', tabindex: '0', text: JSON.stringify( p.preview.data, null, 2 ) } ),
			] );
			var legend = ( p.preview.hiddenKeys || [] ).length ? el( 'p', { className: 'description rkwc-samples-legend' }, [
				el( 'span', { className: 'rkwc-samples-ph', text: t( 'hiddenTag', 'hidden' ) } ),
				' ' + t( 'hiddenLegend' ),
			] ) : null;
			return el( 'div', null, [ legend, receipt( p.preview.data || {}, p.preview.hiddenKeys ), raw ] );
		}

		function receiptView( p ) {
			var key = renderKey( p );
			var box = el( 'div', { className: 'rkwc-samples-render', 'data-rkwc-render': String( p.order.id ) } );
			if ( p.rendered && p.rendered.url && p.rendered.key === key ) {
				box.appendChild( el( 'img', { className: 'rkwc-samples-render__img', src: p.rendered.url, alt: fmt( t( 'receiptAlt', 'Receipt preview for order #%s' ), p.order.number ) } ) );
				if ( hide.customer ) {
					box.appendChild( el( 'p', { className: 'description rkwc-samples-render__note', text: t( 'placeholders', 'Customer details shown as placeholders' ) } ) );
				}
				return box;
			}
			box.classList.add( 'is-loading' );
			box.setAttribute( 'aria-busy', 'true' );
			box.appendChild( el( 'div', { className: 'rkwc-samples-render__skeleton', 'aria-hidden': 'true' }, [ el( 'span' ), el( 'span' ), el( 'span' ), el( 'span' ) ] ) );
			box.appendChild( el( 'p', { className: 'screen-reader-text', text: t( 'rendering', 'Rendering…' ) } ) );
			if ( io ) {
				io.observe( box );
			} else {
				queueRender( p );
			}
			return box;
		}

		function viewSwitch( p, view ) {
			var group = el( 'div', { className: 'rkwc-seg', role: 'group', 'aria-label': t( 'viewAs', 'Preview as' ) } );
			[ [ 'receipt', t( 'viewReceipt', 'Receipt' ) ], [ 'data', t( 'viewData', 'Data sent' ) ] ].forEach( function ( v ) {
				var on  = view === v[ 0 ];
				var btn = el( 'button', { type: 'button', className: 'rkwc-seg__btn' + ( on ? ' is-on' : '' ), 'aria-pressed': on ? 'true' : 'false', 'data-view': v[ 0 ], text: v[ 1 ] } );
				btn.addEventListener( 'click', function () {
					p.view = v[ 0 ];
					if ( v[ 0 ] === 'receipt' && p.rendered && p.rendered.error ) {
						setRendered( p, null ); // try again
					}
					refreshBody( p );
					var again = list.querySelector( '[data-rkwc-body="' + p.order.id + '"] [data-view="' + v[ 0 ] + '"]' );
					if ( again ) {
						again.focus();
					}
				} );
				group.appendChild( btn );
			} );
			return group;
		}

		/** A card's preview area: building / error / Receipt | Data sent. */
		function bodyFor( p ) {
			var wrap = el( 'div', { className: 'rkwc-samples-item__body', 'data-rkwc-body': String( p.order.id ) } );
			if ( ! p.preview ) {
				wrap.appendChild( el( 'div', { className: 'rkwc-samples-paper is-loading' }, [ spinnerText( t( 'buildingPreview', 'Building the preview…' ) ) ] ) );
				return wrap;
			}
			if ( p.preview.error ) {
				wrap.appendChild( notice( 'error', [ t( 'error', 'Error:' ) + ' ' + p.preview.error ] ) );
				return wrap;
			}
			var view = viewOf( p );
			if ( templates.length ) {
				wrap.appendChild( viewSwitch( p, view ) );
			}
			if ( view === 'receipt' ) {
				wrap.appendChild( receiptView( p ) );
			} else {
				if ( p.view !== 'data' && templates.length ) {
					wrap.appendChild( el( 'p', { className: 'description rkwc-samples-render__fail', title: ( p.rendered && p.rendered.error ) || '', text: t( 'renderFailed' ) } ) );
				}
				wrap.appendChild( dataView( p ) );
			}
			return wrap;
		}

		function refreshBody( p ) {
			var old = list.querySelector( '[data-rkwc-body="' + p.order.id + '"]' );
			if ( old ) {
				if ( io ) {
					var box = old.querySelector( '[data-rkwc-render]' );
					if ( box ) {
						io.unobserve( box );
					}
				}
				old.parentNode.replaceChild( bodyFor( p ), old );
			}
		}

		/* ── Selected list ── */

		function render() {
			list.textContent = '';
			list.removeAttribute( 'aria-busy' );
			// A store with no orders yet: only the explanation is useful.
			root.classList.toggle( 'is-empty-store', ! storeHasOrders && ! picks.length );
			var n = includedCount();
			Array.prototype.forEach.call( countEls, function ( c ) {
				c.textContent = fmt( t( 'selectedCount', '%1$d of %2$d selected' ), n, MAX );
			} );
			selTab.textContent = fmt( t( 'tabSelected', 'Selected orders (%d)' ), n );
			sendBtn.disabled = sending || n === 0 || picks.some( function ( p ) {
				return p.include && ( ! p.preview || p.preview.error );
			} );

			if ( ! picks.length ) {
				if ( storeHasOrders ) {
					list.appendChild( el( 'p', { className: 'description rkwc-samples-list__full' , text: t( 'nothingPicked' ) } ) );
				} else {
					list.appendChild( el( 'div', { className: 'rkwc-samples-empty' }, [
						el( 'span', { className: 'dashicons dashicons-cart', 'aria-hidden': 'true' } ),
						el( 'p', { text: t( 'noOrders' ) } ),
					] ) );
				}
				return;
			}

			if ( io ) {
				io.disconnect();
			}

			picks.forEach( function ( p ) {
				var o     = p.order;
				var boxId = 'rkwc-sample-inc-' + o.id;
				var lblId = 'rkwc-sample-lbl-' + o.id;
				var inc   = el( 'input', { type: 'checkbox', id: boxId, 'aria-label': fmt( t( 'includeN', 'Include order #%s' ), o.number ) } );
				inc.checked = p.include;
				inc.addEventListener( 'change', function () {
					if ( inc.checked && includedCount() >= MAX ) {
						inc.checked = false;
						askReplace( p, function () { p.include = true; render(); }, false, inc );
						return;
					}
					p.include = inc.checked;
					render();
					var again = document.getElementById( boxId );
					if ( again ) {
						again.focus();
					}
				} );
				var label = el( 'input', { type: 'text', id: lblId, maxlength: String( cfg.labelMax || 60 ), value: p.label } );
				label.addEventListener( 'input', function () { p.label = label.value; } );
				var removeBtn = el( 'button', { type: 'button', className: 'button-link rkwc-btn-danger-link rkwc-samples-item__remove', text: t( 'remove', 'Remove' ) } );
				removeBtn.addEventListener( 'click', function () {
					picks = picks.filter( function ( x ) { return x !== p; } );
					render();
					syncBrowseButtons();
				} );

				var bodyNode = bodyFor( p );

				var metaBits = [ o.date, o.total, o.shipping || t( 'noShipping', 'No shipping' ) ].filter( Boolean ).join( ' · ' );
				list.appendChild( el( 'div', { className: 'rkwc-samples-item' + ( p.include ? '' : ' is-excluded' ) }, [
					el( 'div', { className: 'rkwc-samples-item__head' }, [
						el( 'label', { className: 'rkwc-samples-item__inc', for: boxId }, [ inc, el( 'strong', { text: fmt( t( 'orderN', 'Order #%s' ), o.number ) } ) ] ),
						p.include ? null : el( 'span', { className: 'rkwc-chip rkwc-chip--warn', text: t( 'notIncluded', 'Not included' ) } ),
						removeBtn,
					] ),
					el( 'div', { className: 'rkwc-samples-item__meta' }, [ el( 'span', { text: metaBits } ) ].concat( tagChips( o ) ) ),
					el( 'div', { className: 'rkwc-samples-item__label' }, [
						el( 'label', { for: lblId, text: t( 'label', 'Name in the designer' ) } ),
						label,
					] ),
					bodyNode,
				] ) );
			} );
		}

		/* ── Adding: by number, from Browse; the 6th asks which to replace ── */

		function addOrder( order ) {
			if ( findPick( order.id ) ) {
				return false;
			}
			var pick = { order: order, label: order.label || '', include: true, preview: null };
			var commit = function () {
				picks.push( pick );
				render();
				loadPreviews( [ pick ] );
				syncBrowseButtons();
			};
			if ( includedCount() >= MAX ) {
				askReplace( pick, commit, true, document.activeElement );
			} else {
				commit();
			}
			return true;
		}

		function closeReplace() {
			replaceDlg.classList.remove( 'is-open' );
			document.body.classList.remove( 'rkwc-modal-open' );
			if ( replaceReturnFocus && document.body.contains( replaceReturnFocus ) ) {
				replaceReturnFocus.focus();
			}
			replaceReturnFocus = null;
		}

		/**
		 * Ask which included order the new one replaces.
		 *
		 * @param {Object}   incoming The pick being added or re-included.
		 * @param {Function} done     Runs after the swap.
		 * @param {boolean}  drop     Remove the replaced order from the list (vs. untick it).
		 * @param {Element}  opener   Where focus goes back to on cancel.
		 */
		function askReplace( incoming, done, drop, opener ) {
			var title = replaceDlg.querySelector( '.rkwc-modal__title' );
			var desc  = replaceDlg.querySelector( '#rkwc-samples-replace-desc' );
			var ul    = replaceDlg.querySelector( '[data-rkwc-samples-replace-list]' );
			replaceReturnFocus = opener || null;
			title.textContent = fmt( t( 'replaceTitle', 'Which order should #%s replace?' ), incoming.order.number );
			desc.textContent = fmt( t( 'replaceDesc', 'You can send up to %d orders. Choose the one to swap out.' ), MAX );
			ul.textContent = '';
			picks.filter( function ( p ) { return p.include; } ).forEach( function ( p ) {
				var btn = el( 'button', { type: 'button', className: 'button', text: t( 'replace', 'Replace this one' ) } );
				btn.addEventListener( 'click', function () {
					if ( drop ) {
						picks = picks.filter( function ( x ) { return x !== p; } );
					} else {
						p.include = false;
					}
					replaceReturnFocus = null;
					closeReplace();
					done();
					syncBrowseButtons();
				} );
				ul.appendChild( el( 'li', null, [
					el( 'span', { className: 'rkwc-samples-replace__what' }, [
						el( 'strong', { text: fmt( t( 'orderN', 'Order #%s' ), p.order.number ) } ),
						p.label ? el( 'span', { className: 'description', text: p.label } ) : null,
					] ),
					btn,
				] ) );
			} );
			replaceDlg.classList.add( 'is-open' );
			document.body.classList.add( 'rkwc-modal-open' );
			var first = ul.querySelector( 'button' );
			if ( first ) {
				first.focus();
			}
		}

		replaceDlg.querySelector( '[data-rkwc-samples-replace-cancel]' ).addEventListener( 'click', closeReplace );
		replaceDlg.addEventListener( 'click', function ( ev ) {
			if ( ev.target === replaceDlg ) {
				closeReplace();
			}
		} );
		document.addEventListener( 'keydown', function ( ev ) {
			if ( ! replaceDlg.classList.contains( 'is-open' ) ) {
				return;
			}
			if ( ev.key === 'Escape' ) {
				closeReplace();
			} else if ( ev.key === 'Tab' ) {
				// Keep focus inside the dialog.
				var f = replaceDlg.querySelectorAll( 'button' );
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

		numForm.querySelector( 'input' ).addEventListener( 'input', function () {
			if ( numMsg.classList.contains( 'is-error' ) ) {
				numMsg.textContent = '';
				numMsg.classList.remove( 'is-error' );
				this.removeAttribute( 'aria-invalid' );
			}
		} );

		numForm.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			var input  = numForm.querySelector( 'input' );
			var btn    = numForm.querySelector( 'button' );
			var number = input.value.trim();
			numMsg.textContent = '';
			numMsg.classList.remove( 'is-error' );
			input.removeAttribute( 'aria-invalid' );
			function fail( text ) {
				numMsg.textContent = text;
				numMsg.classList.add( 'is-error' );
				input.setAttribute( 'aria-invalid', 'true' );
			}
			if ( ! number ) {
				fail( t( 'enterNumber' ) );
				return;
			}
			numMsg.textContent = t( 'loading', 'Loading…' );
			btn.disabled = true;
			post( 'rkwc_samples_orders', { mode: 'number', number: number } ).then( function ( data ) {
				var order = ( data.orders || [] )[ 0 ];
				numMsg.textContent = '';
				if ( order && ! addOrder( order ) ) {
					fail( t( 'alreadyListed' ) );
				} else {
					input.value = '';
				}
			} ).catch( function ( e ) {
				fail( e.message );
			} ).then( function () {
				btn.disabled = false;
			} );
		} );

		/* ── Browse ── */

		function syncBrowseButtons() {
			Array.prototype.forEach.call( browseBody.querySelectorAll( '[data-order-id]' ), function ( btn ) {
				var listed = !! findPick( parseInt( btn.getAttribute( 'data-order-id' ), 10 ) );
				btn.disabled = listed;
				btn.textContent = listed ? '✓ ' + t( 'added', 'Added' ) : t( 'add', 'Add' );
			} );
		}

		function filterValue( name ) {
			var input = root.querySelector( '[data-rkwc-samples-filter="' + name + '"]' );
			return input.type === 'checkbox' ? input.checked : input.value;
		}

		function loadBrowse() {
			browseLoaded = true;
			var table = browseBody.querySelector( 'table' );
			if ( table ) {
				// Keep the old rows in place (dimmed) while the next page loads.
				browseBody.classList.add( 'is-busy' );
				browseBody.setAttribute( 'aria-busy', 'true' );
			} else {
				browseBody.textContent = '';
				browseBody.appendChild( spinnerText( t( 'loading', 'Loading…' ) ) );
			}
			post( 'rkwc_samples_orders', {
				mode: 'browse',
				page: browsePage,
				note: filterValue( 'note' ),
				extra: filterValue( 'extra' ),
				refunded: filterValue( 'refunded' ),
				shipping: filterValue( 'shipping' ),
			} ).then( function ( data ) {
				// Shipping-method filter options (kept once filled).
				if ( shipSelect.options.length <= 1 ) {
					( data.shippingMethods || [] ).forEach( function ( m ) {
						shipSelect.appendChild( el( 'option', { value: m, text: m } ) );
					} );
				}
				browseBody.textContent = '';
				var orders = data.orders || [];
				if ( ! orders.length ) {
					browseBody.appendChild( el( 'p', { className: 'rkwc-samples-browse__none', text: t( 'noMatches' ) } ) );
					return;
				}
				var tbody = el( 'tbody' );
				orders.forEach( function ( o ) {
					var btn = el( 'button', { type: 'button', className: 'button button-small', 'data-order-id': String( o.id ), 'aria-label': fmt( t( 'includeN', 'Include order #%s' ), o.number ), text: t( 'add', 'Add' ) } );
					btn.addEventListener( 'click', function () { addOrder( o ); } );
					tbody.appendChild( el( 'tr', null, [
						el( 'td', { className: 'column-primary', 'data-colname': t( 'colOrder', 'Order' ) }, [ el( 'strong', { text: '#' + o.number } ) ] ),
						el( 'td', { 'data-colname': t( 'colDate', 'Date' ), text: o.date } ),
						el( 'td', { 'data-colname': t( 'colTotal', 'Total' ), text: o.total } ),
						el( 'td', { 'data-colname': t( 'colShipping', 'Shipping method' ), text: o.shipping || t( 'noShipping', 'No shipping' ) } ),
						el( 'td', { 'data-colname': t( 'colDetails', 'Details' ) }, tagChips( o ) ),
						el( 'td', { className: 'rkwc-samples-table__add' }, [ btn ] ),
					] ) );
				} );
				var head = el( 'tr', null, [
					el( 'th', { scope: 'col', className: 'column-primary', text: t( 'colOrder', 'Order' ) } ),
					el( 'th', { scope: 'col', text: t( 'colDate', 'Date' ) } ),
					el( 'th', { scope: 'col', text: t( 'colTotal', 'Total' ) } ),
					el( 'th', { scope: 'col', text: t( 'colShipping', 'Shipping method' ) } ),
					el( 'th', { scope: 'col', text: t( 'colDetails', 'Details' ) } ),
					el( 'th', { scope: 'col', className: 'rkwc-samples-table__add' }, [ el( 'span', { className: 'screen-reader-text', text: t( 'add', 'Add' ) } ) ] ),
				] );
				browseBody.appendChild( el( 'table', { className: 'widefat striped rkwc-samples-table' }, [ el( 'thead', null, [ head ] ), tbody ] ) );

				if ( data.pages > 1 ) {
					var prev = el( 'button', { type: 'button', className: 'button', text: t( 'prev', '‹ Newer' ) } );
					var next = el( 'button', { type: 'button', className: 'button', text: t( 'next', 'Older ›' ) } );
					prev.disabled = data.page <= 1;
					next.disabled = data.page >= data.pages;
					prev.addEventListener( 'click', function () { browsePage = data.page - 1; loadBrowse(); } );
					next.addEventListener( 'click', function () { browsePage = data.page + 1; loadBrowse(); } );
					browseBody.appendChild( el( 'div', { className: 'rkwc-samples-pager' }, [
						prev,
						el( 'span', { className: 'rkwc-samples-pager__of', text: fmt( t( 'pageOf', 'Page %1$d of %2$d' ), data.page, data.pages ) } ),
						next,
					] ) );
				}
				syncBrowseButtons();
			} ).catch( function ( e ) {
				browseBody.textContent = '';
				browseBody.appendChild( notice( 'error', [ t( 'error', 'Error:' ) + ' ' + e.message ] ) );
			} ).then( function () {
				browseBody.classList.remove( 'is-busy' );
				browseBody.removeAttribute( 'aria-busy' );
			} );
		}

		/* ── Tabs: Selected orders / Browse your orders ── */

		function showTab( key, focus ) {
			tabs.forEach( function ( tab ) {
				var on    = tab.getAttribute( 'data-rkwc-samples-tab' ) === key;
				var panel = document.getElementById( tab.getAttribute( 'aria-controls' ) );
				tab.classList.toggle( 'nav-tab-active', on );
				tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				tab.tabIndex = on ? 0 : -1;
				if ( panel ) {
					panel.hidden = ! on;
				}
				if ( on && focus ) {
					tab.focus();
				}
			} );
			if ( key === 'browse' && ! browseLoaded ) {
				loadBrowse();
			}
		}

		tabs.forEach( function ( tab, i ) {
			tab.addEventListener( 'click', function () {
				showTab( tab.getAttribute( 'data-rkwc-samples-tab' ), false );
			} );
			tab.addEventListener( 'keydown', function ( ev ) {
				var rtl  = document.documentElement.dir === 'rtl' || document.body.classList.contains( 'rtl' );
				var step = { ArrowRight: rtl ? -1 : 1, ArrowLeft: rtl ? 1 : -1 }[ ev.key ];
				var to   = null;
				if ( step ) {
					to = tabs[ ( i + step + tabs.length ) % tabs.length ];
				} else if ( ev.key === 'Home' ) {
					to = tabs[ 0 ];
				} else if ( ev.key === 'End' ) {
					to = tabs[ tabs.length - 1 ];
				}
				if ( to ) {
					ev.preventDefault();
					showTab( to.getAttribute( 'data-rkwc-samples-tab' ), true );
				}
			} );
		} );
		Array.prototype.forEach.call( root.querySelectorAll( '[data-rkwc-samples-filter]' ), function ( input ) {
			input.addEventListener( 'change', function () {
				browsePage = 1;
				loadBrowse();
			} );
		} );

		/* ── Hiding options: re-preview everything ── */

		Array.prototype.forEach.call( root.querySelectorAll( '[data-rkwc-samples-hide]' ), function ( box ) {
			box.addEventListener( 'change', function () {
				var which = box.getAttribute( 'data-rkwc-samples-hide' );
				hide[ which ] = box.checked;
				loadPreviews();
				if ( which === 'customer' ) {
					// Remembered for next time (Send remembers both).
					post( 'rkwc_samples_settings', { hide_customer: box.checked } ).catch( function () {} );
				}
			} );
		} );

		/* ── Send (the only network send of order data) ── */

		function showResult( type, children ) {
			result.textContent = '';
			result.hidden = false;
			result.appendChild( notice( type, children ) );
		}

		sendBtn.addEventListener( 'click', function () {
			var chosen = picks.filter( function ( p ) { return p.include; } );
			if ( ! chosen.length ) {
				showResult( 'warning', [ t( 'nothingPicked' ) ] );
				return;
			}
			sending = true;
			render();
			sendBtn.classList.add( 'is-busy' );
			sendBtn.textContent = t( 'sending', 'Sending…' );
			result.hidden = true;
			doneEl.hidden = true;
			post( 'rkwc_samples_send', {
				orders: JSON.stringify( chosen.map( function ( p ) {
					return { id: p.order.id, label: p.label };
				} ) ),
				hideCustomer: hide.customer,
				hideNotes: hide.notes,
			} ).then( function ( data ) {
				showResult( 'success', [ el( 'strong', { text: data.text || '' } ) ] );
				statusEl.textContent = '';
				doneEl.hidden = false;
				try {
					document.dispatchEvent( new CustomEvent( 'rkwc:samples-status', { detail: data } ) );
				} catch ( e ) { /* old browser: the strip updates on reload */ }
			} ).catch( function ( e ) {
				showResult( 'error', [ el( 'strong', { text: t( 'sendFailed', 'The sample orders were not sent.' ) } ), ' ' + e.message ] );
			} ).then( function () {
				sending = false;
				sendBtn.classList.remove( 'is-busy' );
				sendBtn.textContent = sendLabel;
				render();
			} );
		} );

		/* ── Start: the orders already on ReceiptKit (ticked), else suggestions ── */

		function setList( orders ) {
			picks = ( orders || [] ).map( function ( o ) {
				return { order: o, label: o.label || '', include: true, preview: null };
			} );
			storeHasOrders = storeHasOrders || picks.length > 0;
			render();
			syncBrowseButtons();
			loadPreviews();
		}

		function showCurrent( introText ) {
			currentTxt.textContent = introText || '';
			currentBox.hidden = ! introText;
			suggestDesc.hidden = !! introText;
		}

		function listError( e ) {
			list.textContent = '';
			list.removeAttribute( 'aria-busy' );
			list.appendChild( notice( 'error', [ t( 'error', 'Error:' ) + ' ' + e.message ] ) );
		}

		var ready = post( 'rkwc_samples_orders', { mode: 'start' } ).then( function ( data ) {
			showCurrent( data.current ? data.intro : '' );
			missingEl.textContent = data.missing || '';
			missingEl.hidden = ! data.missing;
			// "Replaces the 5 sample orders you sent on …"; empty when there are none.
			statusEl.textContent = data.status || '';
			setList( data.orders );
		} ).catch( listError );

		startOver.addEventListener( 'click', function () {
			startOver.disabled = true;
			list.textContent = '';
			list.setAttribute( 'aria-busy', 'true' );
			list.appendChild( spinnerText( t( 'loading', 'Loading…' ) ) );
			post( 'rkwc_samples_orders', { mode: 'suggested' } ).then( function ( data ) {
				showCurrent( '' );
				missingEl.hidden = true;
				setList( data.orders );
				selTab.focus();
			} ).catch( listError ).then( function () {
				startOver.disabled = false;
			} );
		} );

		return {
			/**
			 * Add an order (a list row) to the selection once the list has
			 * loaded; the 6th asks which to replace. Nothing is sent.
			 */
			add: function ( order ) {
				return ready.then( function () {
					showTab( 'selected', false );
					if ( ! addOrder( order ) ) {
						showResult( 'info', [ t( 'alreadyListed' ) ] );
					}
				} );
			},
		};
	}

	function boot() {
		var card   = document.querySelector( '[data-rkwc-samples-card]' );
		var review = document.querySelector( '[data-rkwc-samples-review]' );
		if ( ! card ) {
			return;
		}
		var reviewApi = null;

		// Lazy: nothing is fetched until the tab is on screen (and, for the
		// review UI, the feature is on).
		function maybeStartReview() {
			if ( reviewApi || ! review || review.hidden || review.offsetParent === null ) {
				return;
			}
			reviewApi = initReview( review );
		}

		var loadStatus = initCard( card, function ( on ) {
			if ( review ) {
				review.hidden = ! on;
			}
			maybeStartReview();
		} );

		function onShown() {
			loadStatus();
			maybeStartReview();
		}
		onShown();
		document.addEventListener( 'rkwc:tab', function () { setTimeout( onShown, 0 ); } );
		window.addEventListener( 'hashchange', function () { setTimeout( onShown, 0 ); } );

		/**
		 * "Use as sample" from the Templates tab: open this tab and add the
		 * order to the selection (through the normal add flow, including the
		 * replace dialog). If the feature is off, ask to switch it on first.
		 * Nothing is sent until Send.
		 *
		 * @param {number} orderId
		 * @return {Promise<boolean>} false when the owner declined.
		 */
		window.RKWCSamples = {
			useOrder: function ( orderId ) {
				var tabBtn = document.getElementById( 'rkwc-tabbtn-sample-orders' );
				var toggle = card.querySelector( '[data-rkwc-samples-setting="enabled"]' );
				if ( toggle && ! toggle.checked ) {
					if ( ! window.confirm( t( 'turnOnFirst' ) ) ) {
						return Promise.resolve( false );
					}
				}
				if ( tabBtn ) {
					tabBtn.click();
				}
				if ( toggle && ! toggle.checked ) {
					toggle.checked = true;
					toggle.dispatchEvent( new Event( 'change' ) );
				}
				maybeStartReview();
				if ( ! reviewApi ) {
					return Promise.resolve( false );
				}
				review.scrollIntoView( { block: 'start' } );
				return post( 'rkwc_samples_orders', { mode: 'id', id: orderId } ).then( function ( data ) {
					var order = ( data.orders || [] )[ 0 ];
					return order ? reviewApi.add( order ).then( function () { return true; } ) : false;
				} ).catch( function ( e ) {
					window.alert( t( 'error', 'Error:' ) + ' ' + e.message );
					return false;
				} );
			},
		};
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
