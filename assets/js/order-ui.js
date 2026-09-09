/**
 * Order-screen meta box: keep the Print / Preview links in sync with the
 * chosen template and refund.
 */
( function () {
	'use strict';

	var box = document.querySelector( '.rkwc-mb' );
	if ( ! box ) {
		return;
	}

	var tplSel    = box.querySelector( '[data-rkwc-mb-template]' );
	var refundSel = box.querySelector( '[data-rkwc-mb-refund]' );
	var printA    = box.querySelector( '[data-rkwc-mb-print]' );
	var previewA  = box.querySelector( '[data-rkwc-mb-preview]' );

	function withParams( base ) {
		try {
			var u = new URL( base, window.location.origin );
			if ( tplSel ) {
				u.searchParams.set( 'template', tplSel.value );
			}
			if ( refundSel ) {
				if ( refundSel.value && refundSel.value !== '0' ) {
					u.searchParams.set( 'refund', refundSel.value );
				} else {
					u.searchParams.delete( 'refund' );
				}
			}
			return u.toString();
		} catch ( e ) {
			return base;
		}
	}

	function sync() {
		if ( printA ) {
			printA.href = withParams( box.getAttribute( 'data-rkwc-print' ) || printA.href );
		}
		if ( previewA ) {
			previewA.href = withParams( box.getAttribute( 'data-rkwc-preview' ) || previewA.href );
		}
	}

	if ( tplSel ) {
		tplSel.addEventListener( 'change', sync );
	}
	if ( refundSel ) {
		refundSel.addEventListener( 'change', sync );
	}
	sync();
} )();
