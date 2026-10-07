/**
 * ReceiptKit for WooCommerce — deactivation feedback dialog (Plugins screen).
 *
 * Clicking this plugin's "Deactivate" link opens #rkwc-feedback (markup from
 * class-rk-feedback.php) instead of deactivating straight away. "Send &
 * deactivate" posts the answer to admin-ajax (the server sends it on to
 * ReceiptKit), then follows the original link whatever happened, after at
 * most cfg.timeout ms. "Skip & deactivate" just follows the link. Esc, the
 * close button or a click outside the dialog closes it without deactivating.
 *
 * Config: window.rkwcFeedback (localized by class-rk-feedback.php).
 */
( function () {
	'use strict';

	var cfg = window.rkwcFeedback;
	var dialog = document.getElementById( 'rkwc-feedback' );
	if ( ! cfg || ! dialog || typeof dialog.showModal !== 'function' ) {
		return; // No <dialog> support: the link deactivates as usual.
	}

	var row = document.querySelector( 'tr[data-plugin="' + cfg.plugin + '"]' );
	var link = row ? row.querySelector( '.deactivate a' ) : null;
	if ( ! link ) {
		return;
	}

	var sendBtn = dialog.querySelector( '[data-rkwc-send]' );
	var skipBtn = dialog.querySelector( '[data-rkwc-skip]' );
	var note = document.getElementById( 'rkwc-feedback-note' );
	var contact = document.getElementById( 'rkwc-feedback-contact' );
	var emailRow = document.getElementById( 'rkwc-feedback-email-row' );
	var email = document.getElementById( 'rkwc-feedback-email' );
	var leaving = false;

	function reason() {
		var checked = dialog.querySelector( 'input[name="rkwc_reason"]:checked' );
		return checked ? checked.value : '';
	}

	function deactivate() {
		leaving = true;
		window.location.href = link.href;
	}

	link.addEventListener( 'click', function ( e ) {
		e.preventDefault();
		dialog.showModal();
		var first = dialog.querySelector( 'input[name="rkwc_reason"]' );
		if ( first ) {
			first.focus();
		}
	} );

	// Return focus to the link when closed without deactivating.
	dialog.addEventListener( 'close', function () {
		if ( ! leaving ) {
			link.focus();
		}
	} );

	// Click on the backdrop (the dialog box itself, outside its form).
	dialog.addEventListener( 'click', function ( e ) {
		if ( e.target === dialog && ! leaving ) {
			dialog.close();
		}
	} );

	// Don't let Esc close it mid-send.
	dialog.addEventListener( 'cancel', function ( e ) {
		if ( leaving ) {
			e.preventDefault();
		}
	} );

	// Enter in a field would submit the method="dialog" form and close it.
	dialog.querySelector( 'form' ).addEventListener( 'submit', function ( e ) {
		e.preventDefault();
	} );

	dialog.querySelectorAll( '[data-rkwc-close]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			dialog.close();
		} );
	} );

	dialog.addEventListener( 'change', function ( e ) {
		if ( e.target && e.target.name === 'rkwc_reason' ) {
			sendBtn.disabled = ! reason();
		}
	} );

	contact.addEventListener( 'change', function () {
		emailRow.hidden = ! contact.checked;
		contact.setAttribute( 'aria-expanded', contact.checked ? 'true' : 'false' );
		if ( contact.checked ) {
			email.focus();
		}
	} );

	skipBtn.addEventListener( 'click', deactivate );

	sendBtn.addEventListener( 'click', function () {
		var picked = reason();
		if ( ! picked || leaving ) {
			return;
		}
		leaving = true;
		sendBtn.disabled = true;
		skipBtn.disabled = true;
		sendBtn.textContent = cfg.sending || 'Sending…';

		var body = new URLSearchParams();
		body.set( 'action', cfg.action );
		body.set( 'nonce', cfg.nonce );
		body.set( 'reason', picked );
		body.set( 'note', ( note.value || '' ).slice( 0, 2000 ) );
		if ( contact.checked ) {
			body.set( 'contact', '1' );
			body.set( 'email', email.value || '' );
		}

		var done = false;
		function finish() {
			if ( ! done ) {
				done = true;
				deactivate();
			}
		}
		// Deactivation is never held up for long, whether or not ReceiptKit answers.
		window.setTimeout( finish, cfg.timeout || 3500 );
		try {
			window.fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: body,
			} ).then( finish, finish );
		} catch ( err ) {
			finish();
		}
	} );
} )();
