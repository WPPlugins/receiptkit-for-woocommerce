/**
 * Shared in-browser receipt previews (window.RKWCPreview), used by the
 * Templates tab and the order screen's Preview dialog.
 *
 * The template JSON comes from this site's admin-ajax (locally cached), an
 * order's receipt data from this site's admin-ajax (the print page's mapper),
 * and ReceiptKit's hosted renderer draws it here, in the browser. Order data
 * is never sent to ReceiptKit to draw a preview. The result is an SVG blob
 * URL for an <img>, so the SVG is never parsed into the page.
 *
 * Config: window.rkwcPreview (see RKWC_Browser_Print::register_preview_script()).
 */
( function () {
	'use strict';

	var cfg  = window.rkwcPreview || {};
	var i18n = cfg.i18n || {};
	var tplCache   = {};
	var orderCache = {};
	var rendererP  = null;

	function unknown() {
		return i18n.unknown || 'Unknown error.';
	}

	/** POST to admin-ajax; resolves with json.data or rejects with its message. */
	function post( fields ) {
		var body = new FormData();
		Object.keys( fields ).forEach( function ( k ) {
			var v = fields[ k ];
			if ( typeof v === 'boolean' ) {
				body.append( k, v ? '1' : '0' );
			} else if ( v !== undefined && v !== null ) {
				body.append( k, v );
			}
		} );
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json().catch( function () {
					throw new Error( unknown() );
				} );
			} )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					throw new Error( ( j && j.data && j.data.message ) || unknown() );
				}
				return j.data;
			} );
	}

	/**
	 * The hosted renderer. Pages that do not enqueue it (the order screen)
	 * set injectRenderer, and it is added on first use.
	 */
	function renderer() {
		if ( ! rendererP ) {
			if ( cfg.injectRenderer && cfg.scriptUrl && ! window.ReceiptKitBrowserPrint ) {
				var s = document.createElement( 'script' );
				s.src = cfg.scriptUrl;
				s.async = true;
				document.head.appendChild( s );
			}
			rendererP = new Promise( function ( resolve, reject ) {
				var tries = 0;
				( function check() {
					var rk = window.ReceiptKitBrowserPrint;
					if ( rk && typeof rk.render === 'function' ) {
						resolve( rk );
					} else if ( ++tries > 100 ) {
						reject( new Error( i18n.scriptError || 'Could not load the ReceiptKit renderer.' ) );
					} else {
						setTimeout( check, 150 );
					}
				} )();
			} );
			// Let a later attempt try again.
			rendererP.catch( function () { rendererP = null; } );
		}
		return rendererP;
	}

	/** A template's JSON (cached per page). */
	function templateJson( id ) {
		if ( ! tplCache[ id ] ) {
			tplCache[ id ] = post( { action: cfg.templateAction || 'rkwc_get_template', _wpnonce: cfg.templateNonce || '', template_id: id } )
				.then( function ( d ) {
					if ( d && d.template ) {
						return d.template;
					}
					throw new Error( unknown() );
				} );
			tplCache[ id ].catch( function () { delete tplCache[ id ]; } );
		}
		return tplCache[ id ];
	}

	/**
	 * An order's receipt data: { id, number, data } (cached per page). With a
	 * refund id, that refund's receipt data instead (+ `refund`).
	 */
	function orderData( id, refundId ) {
		id = String( id );
		var refund = parseInt( refundId, 10 ) || 0;
		var key    = refund ? id + ':' + refund : id;
		if ( ! orderCache[ key ] ) {
			var fields = { action: cfg.orderAction || 'rkwc_preview_order', _wpnonce: cfg.orderNonce || '', order_id: id };
			if ( refund ) {
				fields.refund_id = String( refund );
			}
			orderCache[ key ] = post( fields );
			orderCache[ key ].catch( function () { delete orderCache[ key ]; } );
		}
		return orderCache[ key ];
	}

	/**
	 * Draw a template with some data.
	 *
	 * @param {string} templateId
	 * @param {Object} data
	 * @param {Object} [opts] { sample: true } fills fields the data lacks from
	 *                        the template's own defaults (sample data only);
	 *                        { ownSample: true } puts the template's own sample
	 *                        values FIRST (the store sample ReceiptKit wrote in,
	 *                        as the designer shows it), `data` only filling gaps.
	 * @return {Promise<{url:string, width:number, height:number}>} Revoke url when done.
	 */
	function render( templateId, data, opts ) {
		opts = opts || {};
		return Promise.all( [ renderer(), templateJson( templateId ) ] ).then( function ( r ) {
			var d = data || {};
			if ( opts.ownSample ) {
				var tpl = 'string' === typeof r[ 1 ] ? JSON.parse( r[ 1 ] ) : r[ 1 ];
				d = Object.assign( {}, d );
				( ( tpl && tpl.properties ) || [] ).forEach( function ( p ) {
					if ( p && p.key && undefined !== p.defaultValue ) {
						d[ p.key ] = p.defaultValue;
					}
				} );
			}
			return r[ 0 ].render( { template: r[ 1 ], data: d, fontBaseUrl: cfg.fontBaseUrl, fillFromDefaults: !! opts.sample } );
		} ).then( function ( out ) {
			return {
				url: URL.createObjectURL( new Blob( [ out.svg ], { type: 'image/svg+xml' } ) ),
				width: out.width,
				height: out.height,
			};
		} );
	}

	/** Sample receipt data for a template (refund-shaped for refund templates). */
	function sampleFor( templateName ) {
		return /refund/i.test( templateName || '' ) ? ( cfg.sampleRefund || cfg.sample || {} ) : ( cfg.sample || {} );
	}

	/** The print page for a template, with an order (or one of its refunds) or the sample. */
	function printUrl( templateId, orderId, refundId ) {
		var url = String( cfg.printBase || '' );
		url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'template=' + encodeURIComponent( templateId );
		url += orderId ? '&order=' + encodeURIComponent( orderId ) : '&sample=1';
		if ( orderId && ( parseInt( refundId, 10 ) || 0 ) ) {
			url += '&refund=' + encodeURIComponent( parseInt( refundId, 10 ) );
		}
		return url;
	}

	/* Order lookups for the Templates tab's order picker (settings page only; see RKWC_Order_Picker). */

	function pickerPost( fields ) {
		if ( ! cfg.pickerNonce ) {
			return Promise.reject( new Error( unknown() ) );
		}
		fields.action = cfg.pickerAction || 'rkwc_order_picker';
		fields._ajax_nonce = cfg.pickerNonce;
		return post( fields );
	}

	/** Find an order by the number the owner sees: resolves with a list row. */
	function findOrder( number ) {
		return pickerPost( { mode: 'number', number: number } ).then( function ( d ) {
			var o = ( d.orders || [] )[ 0 ];
			if ( ! o ) {
				throw new Error( unknown() );
			}
			return o;
		} );
	}

	/** The store's most recent orders: resolves with list rows. */
	function recentOrders() {
		return pickerPost( { mode: 'recent' } ).then( function ( d ) {
			return d.orders || [];
		} );
	}

	window.RKWCPreview = {
		post: post,
		renderer: renderer,
		templateJson: templateJson,
		orderData: orderData,
		render: render,
		sampleFor: sampleFor,
		printUrl: printUrl,
		findOrder: findOrder,
		recentOrders: recentOrders,
	};
} )();
