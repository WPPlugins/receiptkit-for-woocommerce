/**
 * ReceiptKit for WooCommerce — admin rule manager.
 *
 * An overview table of print rules (each with an enable/disable toggle, a live
 * health indicator, and a per-row "Test print" button) plus a modal editor. Each
 * rule prints to ONE destination: a bridge → printer → template chosen bridge-first,
 * with the selected bridge's live status shown inline. Changes autosave over AJAX.
 * A row's Test print sends sample data to that rule's own printer.
 *
 * Live device health comes from window.RKWCLive (assets/js/bridge-status.js), which
 * dispatches a `rkwc:live` event whenever bridge/printer status changes.
 */

/* ─────────────────────────────── Settings modal ───────────────────────────── */
( function () {
	'use strict';

	var modal = document.getElementById( 'rkwc-settings-modal' );
	if ( ! modal ) {
		return;
	}
	var wrap = document.querySelector( '.rkwc-wrap' );

	function open() {
		modal.classList.add( 'is-open' );
		document.body.classList.add( 'rkwc-modal-open' );
		var first = modal.querySelector( '#rkwc_api_key' );
		if ( first ) {
			first.focus();
		}
	}

	function close() {
		modal.classList.remove( 'is-open' );
		document.body.classList.remove( 'rkwc-modal-open' );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '[data-rkwc-open-settings]' ), function ( btn ) {
		btn.addEventListener( 'click', open );
	} );
	Array.prototype.forEach.call( modal.querySelectorAll( '[data-rkwc-close-settings]' ), function ( btn ) {
		btn.addEventListener( 'click', close );
	} );

	// Click the backdrop (but not the dialog) to close.
	modal.addEventListener( 'click', function ( e ) {
		if ( e.target === modal ) {
			close();
		}
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key && modal.classList.contains( 'is-open' ) ) {
			close();
		}
	} );

	// First run: no account connected yet → open straight to Connect.
	if ( wrap && '0' === wrap.getAttribute( 'data-rkwc-connected' ) ) {
		open();
	}
} )();

/* ─────────────────────────────── Rule manager ─────────────────────────────── */
( function () {
	'use strict';

	var R = window.rkwcRules;
	var app = document.getElementById( 'rkwc-rules-app' );
	if ( ! R || ! app ) {
		return;
	}

	var i18n      = R.i18n || {};
	var catalog   = R.catalog || {};
	var operators = catalog.operators || {};
	var rules     = Array.isArray( R.rules ) ? R.rules : [];
	var lists     = {
		bridges:   R.bridges || [],
		printers:  R.printers || [],
		templates: R.templates || []
	};

	var fieldsById = {};
	( catalog.fields || [] ).forEach( function ( group ) {
		( group.fields || [] ).forEach( function ( f ) {
			fieldsById[ f.id ] = f;
		} );
	} );

	var lastConnect = document.getElementById( 'rkwc-connect-status' );

	/* ── tiny DOM helper ──────────────────────────────────────────────── */
	function el( tag, attrs, kids ) {
		var node = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( 'text' === k ) {
				node.textContent = v;
			} else if ( 'html' === k ) {
				node.innerHTML = v;
			} else if ( 'class' === k ) {
				node.className = v;
			} else if ( 0 === k.indexOf( 'on' ) && typeof v === 'function' ) {
				node.addEventListener( k.slice( 2 ), v );
			} else if ( false === v || null === v || undefined === v ) {
				/* skip */
			} else {
				node.setAttribute( k, v );
			}
		} );
		( kids || [] ).forEach( function ( c ) {
			if ( null === c || undefined === c || false === c ) {
				return;
			}
			node.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
		} );
		return node;
	}

	function selectEl( options, value, onChange, placeholder, cls ) {
		var sel = el( 'select', { 'class': cls || 'rkwc-select', onchange: onChange } );
		if ( placeholder ) {
			sel.appendChild( el( 'option', { value: '', text: placeholder } ) );
		}
		options.forEach( function ( o ) {
			var opt = el( 'option', { value: o.value, text: o.label } );
			if ( String( o.value ) === String( value ) ) {
				opt.selected = true;
			}
			sel.appendChild( opt );
		} );
		return sel;
	}

	function uid( prefix ) {
		return ( prefix || 'id' ) + '_' + Math.random().toString( 36 ).slice( 2, 12 );
	}

	function defaultRule() {
		return {
			id: uid( 'rule' ),
			name: '',
			enabled: false,
			event: 'status_changed',
			status: 'processing',
			match: 'all',
			conditions: [],
			bridge_id: '',
			printer_endpoint: '',
			template_id: '',
			drawer: 'NONE',
			copies: 1,
			run_once: true,
			allow_manual: true
		};
	}

	function labelFor( arr, value ) {
		for ( var i = 0; i < arr.length; i++ ) {
			if ( String( arr[ i ].value ) === String( value ) ) {
				return arr[ i ].label;
			}
		}
		return value || '';
	}

	function optionExists( arr, value ) {
		for ( var i = 0; i < arr.length; i++ ) {
			if ( String( arr[ i ].value ) === String( value ) ) {
				return true;
			}
		}
		return false;
	}

	// A saved template_id that the org config no longer lists — the template
	// was archived or deleted in the ReceiptKit dashboard. We keep the saved
	// value (prints may still work off the bridge cache) but surface it so the
	// merchant can pick a current template instead of it silently vanishing.
	function templateUnavailable( rule ) {
		return !! rule.template_id && ! optionExists( lists.templates, rule.template_id );
	}

	function operatorsForType( type ) {
		return Object.keys( operators ).filter( function ( k ) {
			return ( operators[ k ].types || [] ).indexOf( type ) >= 0;
		} );
	}

	function opNeedsValue( op ) {
		return 'is_empty' !== op && 'is_not_empty' !== op;
	}

	function printersForBridge( bridgeId ) {
		return lists.printers.filter( function ( p ) {
			return ! bridgeId || p.bridgeId === bridgeId;
		} );
	}

	function bridgeIdForPrinter( endpoint ) {
		var p = lists.printers.filter( function ( x ) { return x.value === endpoint; } )[ 0 ];
		return p ? p.bridgeId : '';
	}

	/* ── Autosave ─────────────────────────────────────────────────────── */
	var saveTimer = null;
	var saveDirty = false; // Unsaved edits exist (a debounce is pending or in flight failed).
	var pill = null;

	function setPill( text, cls ) {
		if ( ! pill ) {
			return;
		}
		pill.textContent = text;
		pill.className = 'rkwc-savepill ' + ( cls || '' );
	}

	function scheduleSave() {
		if ( saveTimer ) {
			clearTimeout( saveTimer );
		}
		saveDirty = true;
		setPill( i18n.saving || 'Saving…', 'is-saving' );
		saveTimer = setTimeout( save, 600 );
	}

	function save() {
		if ( saveTimer ) {
			clearTimeout( saveTimer );
			saveTimer = null;
		}
		saveDirty = false;

		var body = new URLSearchParams();
		body.append( 'action', 'rkwc_save_rules' );
		body.append( '_wpnonce', R.saveNonce );
		body.append( 'rules', JSON.stringify( rules ) );

		fetch( R.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			if ( res && res.success ) {
				setPill( ( i18n.saved || 'Saved' ) + ' ✓', 'is-saved' );
			} else {
				// Keep the edits marked dirty so a later flush retries them.
				saveDirty = true;
				var m = ( res && res.data && res.data.message ) ? res.data.message : '';
				setPill( ( i18n.saveFailed || 'Could not save:' ) + ' ' + m, 'is-error' );
			}
		} ).catch( function ( err ) {
			saveDirty = true;
			setPill( ( i18n.saveFailed || 'Could not save:' ) + ' ' + ( err && err.message ? err.message : '' ), 'is-error' );
		} );
	}

	// Flush a pending debounced save immediately — e.g. when the modal closes,
	// so edits are committed before the merchant navigates away.
	function flushSave() {
		if ( saveTimer || saveDirty ) {
			save();
		}
	}

	// Last-ditch save when the page is being hidden/unloaded while a save is
	// still pending. fetch() would be cancelled mid-flight, so use sendBeacon,
	// which the browser guarantees to deliver even as the page goes away.
	function beaconSave() {
		if ( ! saveTimer && ! saveDirty ) {
			return;
		}
		if ( saveTimer ) {
			clearTimeout( saveTimer );
			saveTimer = null;
		}
		if ( ! navigator.sendBeacon ) {
			save(); // Older browsers: fire a normal (possibly-cancelled) request.
			return;
		}
		try {
			var fd = new FormData();
			fd.append( 'action', 'rkwc_save_rules' );
			fd.append( '_wpnonce', R.saveNonce );
			fd.append( 'rules', JSON.stringify( rules ) );
			if ( navigator.sendBeacon( R.ajaxUrl, fd ) ) {
				saveDirty = false;
			}
		} catch ( e ) {
			/* best-effort */
		}
	}

	window.addEventListener( 'pagehide', beaconSave );
	document.addEventListener( 'visibilitychange', function () {
		if ( 'hidden' === document.visibilityState ) {
			beaconSave();
		}
	} );

	/* ── Summaries + live health ──────────────────────────────────────── */
	function whenSummary( rule ) {
		var when;
		if ( 'manual' === rule.event ) {
			when = 'Manual (order action)';
		} else if ( 'status_changed' === rule.event ) {
			when = 'Order → ' + labelFor( catalog.statuses || [], rule.status );
		} else if ( 'refunded' === rule.event ) {
			when = 'Order refunded';
		} else {
			when = 'Order created';
		}
		if ( rule.conditions && rule.conditions.length ) {
			when += ' · ' + rule.conditions.length + ( 1 === rule.conditions.length ? ' condition' : ' conditions' );
		}
		return when;
	}

	// A complete destination (bridge + printer + template) to show in "Prints to".
	function printsSummary( rule ) {
		if ( ! rule.template_id || ! rule.printer_endpoint ) {
			return null;
		}
		var copies = rule.copies > 1 ? ( ' ×' + rule.copies ) : '';
		return {
			template: labelFor( lists.templates, rule.template_id ),
			printer: labelFor( lists.printers, rule.printer_endpoint ),
			copies: copies
		};
	}

	// Map a RKWCLive health state to a chip class.
	var STATE_CLASS = {
		ready: 'ok', paperlow: 'warn', no_printer: 'warn', checking: 'checking',
		bridge_offline: 'bad', offline: 'bad', paper: 'bad', cover: 'bad'
	};

	// Live device health for a rule that already has a printer selected (ignores template).
	function deviceHealth( rule ) {
		var Live = window.RKWCLive;
		if ( ! Live ) {
			return { cls: 'checking', label: i18n.checking || 'Checking…' };
		}
		var bid = rule.bridge_id || bridgeIdForPrinter( rule.printer_endpoint );
		var h = Live.printerHealth( bid, rule.printer_endpoint );
		return { cls: STATE_CLASS[ h.state ] || 'neutral', label: h.label };
	}

	// Natural-language join: ["a"]→"a"; ["a","b"]→"a and b"; ["a","b","c"]→"a, b and c".
	function joinList( items ) {
		var and = i18n.andWord || 'and';
		if ( items.length <= 1 ) {
			return items[ 0 ] || '';
		}
		if ( 2 === items.length ) {
			return items[ 0 ] + ' ' + and + ' ' + items[ 1 ];
		}
		return items.slice( 0, -1 ).join( ', ' ) + ' ' + and + ' ' + items[ items.length - 1 ];
	}

	// Table status. A switched-off rule never prints, so it shows a neutral
	// "Off" chip instead of device health — a green "Ready" next to an off
	// toggle reads as "this rule is working". Any "what's missing" detail is
	// kept so the merchant can fix and enable in one visit.
	function ruleStatus( rule ) {
		var s = ruleReadiness( rule );
		if ( rule.enabled ) {
			return s;
		}
		return {
			cls: 'neutral',
			chip: i18n.offChip || 'Off',
			detail: s.detail || i18n.offDetail || 'This rule won’t print — switch it on when you’re ready.'
		};
	}

	// Rule readiness. A rule needs a bridge, a printer and a template to work.
	// Returns { cls, chip, detail } — when incomplete, `detail` names exactly what's
	// missing; when complete, falls through to live device health.
	function ruleReadiness( rule ) {
		var missing = [];
		if ( ! rule.bridge_id ) {
			missing.push( i18n.nBridge || 'bridge' );
		}
		if ( ! rule.printer_endpoint ) {
			missing.push( i18n.nPrinter || 'printer' );
		}
		if ( ! rule.template_id ) {
			missing.push( i18n.nTemplate || 'template' );
		}
		if ( missing.length ) {
			return {
				cls: 'bad',
				chip: i18n.notReady || 'Not ready',
				detail: ( i18n.selectMissing || 'Select a %s' ).replace( '%s', joinList( missing ) )
			};
		}
		if ( templateUnavailable( rule ) ) {
			return {
				cls: 'warn',
				chip: i18n.templateMissingChip || 'Template unavailable',
				detail: i18n.templateMissingNote || 'This template is no longer available in ReceiptKit (archived or deleted). Existing prints may still work, but choose a current template to be safe.'
			};
		}
		var h = deviceHealth( rule );
		return { cls: h.cls, chip: h.label, detail: '' };
	}

	function ruleIsComplete( rule ) {
		return !! ( rule.bridge_id && rule.printer_endpoint && rule.template_id );
	}

	/* ── Table render ─────────────────────────────────────────────────── */
	var healthCells = []; // [{ rule, chip, row, toggle }]

	function recipeSelect() {
		var sel = el( 'select', { 'class': 'rkwc-select rkwc-recipe', onchange: function ( e ) {
			var id = e.target.value;
			e.target.value = '';
			if ( ! id ) {
				return;
			}
			var recipe = ( catalog.recipes || [] ).filter( function ( r ) { return r.id === id; } )[ 0 ];
			if ( ! recipe ) {
				return;
			}
			var r = defaultRule();
			Object.keys( recipe.rule || {} ).forEach( function ( k ) { r[ k ] = recipe.rule[ k ]; } );
			r.id = uid( 'rule' );
			r.conditions = ( r.conditions || [] ).slice();
			rules.push( r );
			// A recipe seeds real content (name, event, conditions), so mark it dirty
			// up front — it should persist even if the merchant closes without
			// editing a field.
			scheduleSave();
			openModal( r, true );
		} } );
		sel.appendChild( el( 'option', { value: '', text: i18n.startFromRecipe || 'Start from a recipe' } ) );
		( catalog.recipes || [] ).forEach( function ( rc ) {
			sel.appendChild( el( 'option', { value: rc.id, text: rc.label } ) );
		} );
		return sel;
	}

	function addRule() {
		var r = defaultRule();
		rules.push( r );
		openModal( r, true );
	}

	function render() {
		app.innerHTML = '';
		healthCells = [];

		pill = el( 'span', { 'class': 'rkwc-savepill' } );

		var toolbar = el( 'div', { 'class': 'rkwc-rules-toolbar' }, [
			el( 'button', { type: 'button', 'class': 'button button-primary', text: '+ ' + ( i18n.addRule || 'Add print rule' ), onclick: addRule } ),
			recipeSelect(),
			el( 'button', { type: 'button', 'class': 'button rkwc-refresh-lists', text: '↻', title: 'Refresh lists', onclick: refreshLists } ),
			pill
		] );
		app.appendChild( toolbar );

		if ( ! rules.length ) {
			app.appendChild( el( 'div', { 'class': 'rkwc-empty-card' }, [
				el( 'h3', { text: i18n.emptyTitle || 'No print rules yet' } ),
				el( 'p', { text: i18n.emptyBody || 'A print rule decides what prints, where, and when. Add your first one, or start from a recipe.' } ),
				el( 'button', { type: 'button', 'class': 'button button-primary', text: '+ ' + ( i18n.addRule || 'Add print rule' ), onclick: addRule } )
			] ) );
			return;
		}

		var table = el( 'table', { 'class': 'rkwc-rules-table' } );
		var thead = el( 'thead', {}, [ el( 'tr', {}, [
			el( 'th', { text: i18n.colRule || 'Rule' } ),
			el( 'th', { text: i18n.colWhen || 'When' } ),
			el( 'th', { text: i18n.colPrints || 'Prints to' } ),
			el( 'th', { text: i18n.colStatus || 'Status' } ),
			el( 'th', { 'class': 'rkwc-col-actions', text: i18n.colActions || 'Actions' } )
		] ) ] );
		table.appendChild( thead );
		var tbody = el( 'tbody' );
		rules.forEach( function ( rule, idx ) {
			tbody.appendChild( renderRow( rule, idx ) );
		} );
		table.appendChild( tbody );
		app.appendChild( table );
	}

	function renderRow( rule, index ) {
		var row = el( 'tr', { 'class': rule.enabled ? '' : 'is-disabled' } );

		// Name.
		var nameCell = el( 'td', { 'class': 'rkwc-cell-name' }, [
			rule.name
				? el( 'button', { type: 'button', 'class': 'button-link rkwc-rulelink', text: rule.name, onclick: function () { openModal( rule, false ); } } )
				: el( 'button', { type: 'button', 'class': 'button-link rkwc-rulelink is-untitled', text: '(untitled rule)', onclick: function () { openModal( rule, false ); } } )
		] );

		// When.
		var whenCell = el( 'td', { 'class': 'rkwc-cell-when', text: whenSummary( rule ) } );

		// Prints to.
		var summary = printsSummary( rule );
		var printsCell = el( 'td', { 'class': 'rkwc-cell-prints' } );
		if ( summary ) {
			printsCell.appendChild( el( 'span', { 'class': 'rkwc-prints__tpl', text: summary.template } ) );
			printsCell.appendChild( el( 'span', { 'class': 'rkwc-prints__arrow', text: ' → ' } ) );
			printsCell.appendChild( el( 'span', { 'class': 'rkwc-prints__printer', text: summary.printer + summary.copies } ) );
		} else {
			printsCell.appendChild( el( 'span', { 'class': 'rkwc-prints__none', text: '—' } ) );
		}

		// Status: toggle + readiness chip, plus a specific "what's missing" line.
		var toggle = el( 'input', { type: 'checkbox' } );
		toggle.checked = !! rule.enabled;
		toggle.addEventListener( 'change', function () {
			rule.enabled = toggle.checked;
			row.className = rule.enabled ? '' : 'is-disabled';
			updateHealth();
			scheduleSave();
		} );
		var toggleWrap = el( 'label', { 'class': 'rkwc-switch', title: i18n.enabled || 'Enabled' }, [ toggle, el( 'span', { 'class': 'rkwc-switch__track' } ) ] );

		var chip   = el( 'span', { 'class': 'rkwc-chip' } );
		var detail = el( 'span', { 'class': 'rkwc-status__detail' } );
		var statusCell = el( 'td', { 'class': 'rkwc-cell-status' }, [
			el( 'div', { 'class': 'rkwc-status__row' }, [ toggleWrap, chip ] ),
			detail
		] );

		// Actions.
		var printable = ruleIsComplete( rule );
		var testMsg = el( 'span', { 'class': 'rkwc-testmsg' } );
		var testBtn = el( 'button', {
			type: 'button',
			'class': 'button button-small rkwc-act-test',
			text: i18n.testPrint || 'Test print',
			title: printable ? '' : ( i18n.testNotReady || 'Set a printer and template first' ),
			disabled: printable ? false : 'disabled',
			onclick: function ( e ) { testPrintRule( rule, e.target, testMsg ); }
		} );

		var actions = el( 'td', { 'class': 'rkwc-cell-actions' }, [
			el( 'div', { 'class': 'rkwc-rowbtns' }, [
				testBtn,
				el( 'button', { type: 'button', 'class': 'button button-small rkwc-act-edit', text: i18n.edit || 'Edit', onclick: function () { openModal( rule, false ); } } ),
				el( 'button', { type: 'button', 'class': 'button-link rkwc-act-dup', text: i18n.duplicate || 'Duplicate', onclick: function () {
					var copy = JSON.parse( JSON.stringify( rule ) );
					copy.id = uid( 'rule' );
					copy.name = ( rule.name || 'Rule' ) + ' (copy)';
					rules.splice( index + 1, 0, copy );
					render();
					updateHealth();
					scheduleSave();
				} } ),
				el( 'button', { type: 'button', 'class': 'button-link rkwc-act-del', text: i18n.remove || 'Delete', onclick: function () {
					if ( ! window.confirm( i18n.deleteConfirm || 'Delete this print rule?' ) ) {
						return;
					}
					rules.splice( index, 1 );
					render();
					updateHealth();
					scheduleSave();
				} } )
			] ),
			testMsg
		] );

		row.appendChild( nameCell );
		row.appendChild( whenCell );
		row.appendChild( printsCell );
		row.appendChild( statusCell );
		row.appendChild( actions );

		healthCells.push( { rule: rule, chip: chip, detail: detail } );
		return row;
	}

	// Refresh every row's readiness chip + detail (called on load + on rkwc:live).
	function updateHealth() {
		healthCells.forEach( function ( c ) {
			var s = ruleStatus( c.rule );
			c.chip.textContent = s.chip;
			c.chip.className = 'rkwc-chip rkwc-chip--' + s.cls;
			if ( c.detail ) {
				c.detail.textContent = s.detail || '';
				c.detail.style.display = s.detail ? '' : 'none';
			}
		} );
	}

	/* ── Modal editor ─────────────────────────────────────────────────── */
	var modal = null, modalBody = null, modalTitle = null, editing = null, editingIsNew = false, modalTestResult = null;

	function isBlankRule( rule ) {
		return ! rule.name && ! rule.template_id && ! rule.printer_endpoint &&
			( ! rule.conditions || ! rule.conditions.length );
	}

	function buildModalShell() {
		if ( modal ) {
			return;
		}
		modalTitle = el( 'h2', { 'class': 'rkwc-modal__title' } );
		modalBody  = el( 'div', { 'class': 'rkwc-modal__body' } );

		var closeBtn = el( 'button', { type: 'button', 'class': 'rkwc-modal__close', 'aria-label': 'Close', text: '✕', onclick: closeModal } );
		var head = el( 'div', { 'class': 'rkwc-modal__head' }, [ modalTitle, closeBtn ] );
		var foot = el( 'div', { 'class': 'rkwc-modal__foot' }, [
			el( 'button', { type: 'button', 'class': 'button button-primary rkwc-modal__done', text: i18n.done || 'Done', onclick: closeModal } )
		] );

		var dialog  = el( 'div', { 'class': 'rkwc-modal', role: 'dialog', 'aria-modal': 'true' }, [ head, modalBody, foot ] );
		var overlay = el( 'div', { 'class': 'rkwc-modal-overlay' }, [ dialog ] );
		overlay.addEventListener( 'click', function ( e ) {
			if ( e.target === overlay ) {
				closeModal();
			}
		} );
		document.body.appendChild( overlay );
		modal = overlay;

		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && modal && modal.classList.contains( 'is-open' ) ) {
				closeModal();
			}
		} );
	}

	function openModal( rule, isNew ) {
		buildModalShell();
		editing = rule;
		editingIsNew = !! isNew;

		// Bridge-first convenience: default to the only bridge, then the only printer.
		if ( ! rule.bridge_id && lists.bridges.length === 1 ) {
			rule.bridge_id = lists.bridges[ 0 ].value;
		}
		if ( ! rule.printer_endpoint && rule.bridge_id ) {
			var ps = printersForBridge( rule.bridge_id );
			if ( ps.length === 1 ) {
				rule.printer_endpoint = ps[ 0 ].value;
			}
		}

		modalTitle.textContent = isNew ? ( i18n.newRule || 'New print rule' ) : ( i18n.editRule || 'Edit print rule' );
		renderModalBody();
		modal.classList.add( 'is-open' );
		document.body.classList.add( 'rkwc-modal-open' );

		var nameInput = modalBody.querySelector( '.rkwc-modal__name' );
		if ( nameInput ) {
			nameInput.focus();
		}
		refreshModalLive();
		// Names change in the ReceiptKit dashboard (template renames, new
		// printers) without this page knowing — re-fetch the lists uncached
		// every time the editor opens so its dropdowns are never stale.
		refreshLists();
	}

	function closeModal() {
		if ( ! modal ) {
			return;
		}
		modal.classList.remove( 'is-open' );
		document.body.classList.remove( 'rkwc-modal-open' );

		// Drop a just-added rule the user never configured, so the table never
		// shows a phantom blank row.
		if ( editing && editingIsNew && isBlankRule( editing ) ) {
			var i = rules.indexOf( editing );
			if ( i >= 0 ) {
				rules.splice( i, 1 );
			}
		}
		editing = null;
		editingIsNew = false;
		render();
		updateHealth();

		// Commit any pending edits now rather than waiting out the debounce —
		// the merchant may navigate away (e.g. to refund an order) immediately.
		flushSave();
	}

	function fieldRow( label, control, hint ) {
		var kids = [ el( 'span', { 'class': 'rkwc-frow__label', text: label } ), control ];
		if ( hint ) {
			kids.push( el( 'span', { 'class': 'rkwc-frow__hint description', text: hint } ) );
		}
		return el( 'div', { 'class': 'rkwc-frow' }, kids );
	}

	function renderModalBody() {
		var rule = editing;
		if ( ! rule ) {
			return;
		}
		modalBody.innerHTML = '';
		modalTestResult = null;

		// A freshly added blank rule starts switched off (recipes start on) —
		// say so up front, so the off toggle in the table reads as intent.
		if ( editingIsNew && ! rule.enabled ) {
			modalBody.appendChild( el( 'p', { 'class': 'rkwc-newrule-note description', text: i18n.newRuleOff || 'New rules start switched off — set it up, send a test print, then switch it on from the rules table.' } ) );
		}

		/* Name */
		var nameInput = el( 'input', { type: 'text', 'class': 'regular-text rkwc-modal__name', value: rule.name, placeholder: 'e.g. Order receipt' } );
		nameInput.addEventListener( 'input', function () {
			rule.name = nameInput.value;
			scheduleSave();
		} );
		modalBody.appendChild( fieldRow( i18n.ruleName || 'Rule name', nameInput ) );

		/* ── WHEN ── */
		modalBody.appendChild( el( 'h3', { 'class': 'rkwc-modal__section', text: i18n.when || 'When' } ) );
		var whenControls = el( 'div', { 'class': 'rkwc-when__controls' } );
		whenControls.appendChild( selectEl( catalog.events || [], rule.event, function ( e ) {
			rule.event = e.target.value;
			renderModalBody();
			scheduleSave();
		}, null, 'rkwc-select' ) );
		if ( 'status_changed' === rule.event ) {
			whenControls.appendChild( el( 'span', { 'class': 'rkwc-inlabel', text: i18n.toStatus || 'to' } ) );
			whenControls.appendChild( selectEl( catalog.statuses || [], rule.status, function ( e ) {
				rule.status = e.target.value;
				scheduleSave();
			}, null, 'rkwc-select' ) );
		}
		modalBody.appendChild( whenControls );

		/* ── IF ── */
		modalBody.appendChild( el( 'h3', { 'class': 'rkwc-modal__section', text: i18n.ifLead || 'If' } ) );

		var condWrap = el( 'div', { 'class': 'rkwc-if' } );

		if ( ! rule.conditions.length ) {
			// No conditions is the default: show a clear, trigger-aware empty state
			// instead of an editable row, so the merchant knows exactly what fires.
			condWrap.appendChild( el( 'div', { 'class': 'rkwc-nocond-card' }, [
				el( 'p', { 'class': 'rkwc-nocond-card__title', text: i18n.noCondTitle || 'No conditions configured' } ),
				el( 'p', { 'class': 'rkwc-nocond-card__sub description', text: noConditionSubtext( rule ) } )
			] ) );
		} else {
			// The ALL/ANY choice only means something with two or more conditions.
			if ( rule.conditions.length > 1 ) {
				var matchSel = selectEl(
					[ { value: 'all', label: i18n.ifAll || 'Match ALL of these' }, { value: 'any', label: i18n.ifAny || 'Match ANY of these' } ],
					rule.match,
					function ( e ) { rule.match = e.target.value; scheduleSave(); },
					null,
					'rkwc-select rkwc-match'
				);
				condWrap.appendChild( el( 'div', { 'class': 'rkwc-if__head' }, [
					el( 'span', { 'class': 'rkwc-if__lead', text: i18n.matchLead || 'Print when' } ),
					matchSel
				] ) );
			}

			var table = el( 'table', { 'class': 'rkwc-cond-table' } );
			table.appendChild( el( 'thead', {}, [ el( 'tr', {}, [
				el( 'th', { 'class': 'rkwc-cond-table__field', text: i18n.colField || 'Field' } ),
				el( 'th', { 'class': 'rkwc-cond-table__op', text: i18n.colOperator || 'Condition' } ),
				el( 'th', { 'class': 'rkwc-cond-table__val', text: i18n.colValue || 'Value' } ),
				el( 'th', { 'class': 'rkwc-cond-table__act', 'aria-label': i18n.remove || 'Remove' } )
			] ) ] ) );
			var tbody = el( 'tbody' );
			rule.conditions.forEach( function ( cond, ci ) {
				tbody.appendChild( renderConditionRow( rule, cond, ci ) );
			} );
			table.appendChild( tbody );
			condWrap.appendChild( table );
		}

		condWrap.appendChild( el( 'button', { type: 'button', 'class': 'button rkwc-addcond', text: '+ ' + ( i18n.addCondition || 'Add condition' ), onclick: function () {
			rule.conditions.push( { field: '', operator: 'eq', value: '' } );
			renderModalBody();
			scheduleSave();
		} } ) );
		modalBody.appendChild( condWrap );

		/* ── THEN (destination) ── */
		modalBody.appendChild( el( 'h3', { 'class': 'rkwc-modal__section', text: i18n.destination || 'Print destination' } ) );
		modalBody.appendChild( renderDestination( rule ) );

		/* ── Options ── */
		var opts = el( 'div', { 'class': 'rkwc-rule__opts' }, [
			checkboxLabel( i18n.runOnce || 'Only once per order', rule.run_once, function ( v ) { rule.run_once = v; scheduleSave(); } ),
			checkboxLabel( i18n.allowManual || 'Also add to the order Print menu', rule.allow_manual, function ( v ) { rule.allow_manual = v; scheduleSave(); } )
		] );
		modalBody.appendChild( opts );

		/* ── Test against a recent order ── */
		var testResult = el( 'div', { 'class': 'rkwc-rule__testresult', 'aria-live': 'polite' } );
		modalTestResult = testResult;
		var testBtn = el( 'button', { type: 'button', 'class': 'button rkwc-modal__test', text: i18n.test ? ( i18n.test + ' against a recent order' ) : 'Test against a recent order', onclick: function ( e ) { testRule( rule, testResult, e.target ); } } );
		modalBody.appendChild( el( 'div', { 'class': 'rkwc-modal__testrow' }, [ testBtn ] ) );
		modalBody.appendChild( testResult );
	}

	function renderDestination( rule ) {
		var wrap = el( 'div', { 'class': 'rkwc-dest' } );

		/* Bridge (first) + live status */
		var bridgeStatus = el( 'span', { 'class': 'rkwc-livestatus rkwc-livestatus--bridge' } );
		var bridgeSel = selectEl( lists.bridges, rule.bridge_id, function ( e ) {
			rule.bridge_id = e.target.value;
			// Clear a printer that no longer belongs to the chosen bridge; auto-pick if only one.
			var still = printersForBridge( rule.bridge_id ).some( function ( p ) { return p.value === rule.printer_endpoint; } );
			if ( ! still ) {
				rule.printer_endpoint = '';
			}
			var ps = printersForBridge( rule.bridge_id );
			if ( ! rule.printer_endpoint && ps.length === 1 ) {
				rule.printer_endpoint = ps[ 0 ].value;
			}
			renderModalBody();
			scheduleSave();
			refreshModalLive();
		}, i18n.selectBridge || '— Select a bridge —', 'rkwc-select' );
		wrap.appendChild( fieldRow( i18n.bridge || 'Bridge', el( 'span', { 'class': 'rkwc-dest__control' }, [ bridgeSel, bridgeStatus ] ),
			lists.bridges.length === 1 ? ( i18n.oneBridge || 'One bridge on your account' ) : null ) );

		/* Printer (filtered to bridge) + live health */
		var printerStatus = el( 'span', { 'class': 'rkwc-livestatus rkwc-livestatus--printer' } );
		var bridgePrinters = printersForBridge( rule.bridge_id );
		var printerControl;
		if ( ! rule.bridge_id ) {
			printerControl = el( 'select', { 'class': 'rkwc-select', disabled: 'disabled' }, [ el( 'option', { text: i18n.selectBridge || '— Select a bridge first —' } ) ] );
		} else if ( ! bridgePrinters.length ) {
			printerControl = el( 'select', { 'class': 'rkwc-select', disabled: 'disabled' }, [ el( 'option', { text: i18n.noPrintersOnBridge || 'No printers on this bridge.' } ) ] );
		} else {
			printerControl = selectEl( bridgePrinters, rule.printer_endpoint, function ( e ) {
				rule.printer_endpoint = e.target.value;
				scheduleSave();
				refreshModalLive();
			}, i18n.selectPrinter || '— Select a printer —', 'rkwc-select' );
		}
		wrap.appendChild( fieldRow( i18n.printer || 'Printer', el( 'span', { 'class': 'rkwc-dest__control' }, [ printerControl, printerStatus ] ) ) );

		/* Template */
		var templateMissing = templateUnavailable( rule );
		var templateSel = selectEl( lists.templates, rule.template_id, function ( e ) {
			rule.template_id = e.target.value;
			scheduleSave();
		}, i18n.selectTemplate || '— Select a template —', 'rkwc-select' );
		if ( templateMissing ) {
			// Inject a selected placeholder for the archived/removed template so
			// the saved value is preserved and visible rather than reset to blank.
			var missingOpt = el( 'option', {
				value: rule.template_id,
				text: i18n.templateMissingOption || 'Unavailable template'
			} );
			missingOpt.selected = true;
			templateSel.appendChild( missingOpt );
			templateSel.classList.add( 'rkwc-select--warn' );
		}
		wrap.appendChild( fieldRow( i18n.template || 'Template', templateSel ) );
		if ( templateMissing ) {
			wrap.appendChild( el( 'p', { 'class': 'rkwc-field-note rkwc-field-note--warn',
				text: i18n.templateMissingNote || 'This template is no longer available in ReceiptKit (archived or deleted). Existing prints may still work, but choose a current template to be safe.' } ) );
		}

		/* Drawer + copies */
		var drawerSel = selectEl( catalog.drawers || [], rule.drawer, function ( e ) {
			rule.drawer = e.target.value;
			scheduleSave();
		}, null, 'rkwc-select' );
		var copies = el( 'input', { type: 'number', min: '1', max: '20', 'class': 'rkwc-action__copies', value: rule.copies || 1 } );
		copies.addEventListener( 'input', function () {
			rule.copies = Math.max( 1, parseInt( copies.value, 10 ) || 1 );
			scheduleSave();
		} );
		var dc = el( 'div', { 'class': 'rkwc-dest__row' }, [
			fieldRow( i18n.drawerLabel || 'Cash drawer', drawerSel ),
			fieldRow( i18n.copies || 'Copies', copies )
		] );
		wrap.appendChild( dc );

		return wrap;
	}

	// Update the two live-status lines in the open modal.
	function refreshModalLive() {
		if ( ! modal || ! modal.classList.contains( 'is-open' ) || ! editing ) {
			return;
		}
		var rule = editing;
		var bEl = modalBody.querySelector( '.rkwc-livestatus--bridge' );
		var pEl = modalBody.querySelector( '.rkwc-livestatus--printer' );
		var Live = window.RKWCLive;

		if ( bEl ) {
			bEl.className = 'rkwc-livestatus rkwc-livestatus--bridge';
			if ( ! rule.bridge_id ) {
				bEl.textContent = '';
			} else if ( ! Live ) {
				bEl.textContent = '• ' + ( i18n.checking || 'Checking…' );
				bEl.classList.add( 'is-checking' );
			} else {
				var online = Live.bridgeOnline( rule.bridge_id );
				if ( online === undefined ) {
					bEl.textContent = '• ' + ( i18n.checking || 'Checking…' );
					bEl.classList.add( 'is-checking' );
				} else if ( online ) {
					bEl.textContent = '● ' + ( ( i18n.destOnline || 'Bridge online' ) );
					bEl.classList.add( 'is-ok' );
				} else {
					bEl.textContent = '● ' + ( ( i18n.destOffline || 'Bridge offline' ) );
					bEl.classList.add( 'is-bad' );
				}
			}
		}

		if ( pEl ) {
			pEl.className = 'rkwc-livestatus rkwc-livestatus--printer';
			if ( ! rule.printer_endpoint ) {
				pEl.textContent = '';
			} else {
				var h = deviceHealth( rule );
				pEl.textContent = '● ' + h.label;
				pEl.classList.add( 'is-' + ( 'ok' === h.cls ? 'ok' : ( 'bad' === h.cls ? 'bad' : ( 'warn' === h.cls ? 'warn' : 'checking' ) ) ) );
			}
		}
	}

	function checkboxLabel( text, checked, onChange ) {
		var cb = el( 'input', { type: 'checkbox' } );
		cb.checked = !! checked;
		cb.addEventListener( 'change', function () { onChange( cb.checked ); } );
		return el( 'label', { 'class': 'rkwc-opt' }, [ cb, el( 'span', { text: text } ) ] );
	}

	// Plain-language description of when a rule with no conditions fires, keyed off
	// its trigger so the empty state reads truthfully (a manual rule never
	// auto-prints; a status rule names the status it waits for).
	function noConditionSubtext( rule ) {
		var lead;
		if ( 'manual' === rule.event ) {
			lead = i18n.noCondManual || 'This rule prints only when you run it from the order’s “Actions” menu.';
			return lead; // manual rules aren't narrowed by conditions, so no "add one" nudge.
		} else if ( 'refunded' === rule.event ) {
			lead = i18n.noCondRefunded || 'This rule prints every time an order is refunded.';
		} else if ( 'created' === rule.event ) {
			lead = i18n.noCondCreated || 'This rule prints every time an order is created.';
		} else {
			var statusLabel = labelFor( catalog.statuses || [], rule.status ) || rule.status;
			lead = ( i18n.noCondStatus || 'This rule prints every time an order changes to %s.' ).replace( '%s', statusLabel );
		}
		return lead + ' ' + ( i18n.noCondAdd || 'Add a condition to limit it to only some orders.' );
	}

	function renderConditionRow( rule, cond, ci ) {
		var field = fieldsById[ cond.field ];
		var type = field ? field.type : 'text';

		var fieldSel = el( 'select', { 'class': 'rkwc-select rkwc-cond__field', onchange: function ( e ) {
			cond.field = e.target.value;
			var nf = fieldsById[ cond.field ];
			var ops = nf ? operatorsForType( nf.type ) : [ 'eq' ];
			cond.operator = ops[ 0 ] || 'eq';
			cond.value = '';
			renderModalBody();
			scheduleSave();
		} } );
		fieldSel.appendChild( el( 'option', { value: '', text: i18n.selectField || '— Choose a field —' } ) );
		( catalog.fields || [] ).forEach( function ( group ) {
			var og = el( 'optgroup', { label: group.group } );
			( group.fields || [] ).forEach( function ( f ) {
				var opt = el( 'option', { value: f.id, text: f.label } );
				if ( f.id === cond.field ) {
					opt.selected = true;
				}
				og.appendChild( opt );
			} );
			fieldSel.appendChild( og );
		} );

		var opOptions = operatorsForType( type ).map( function ( k ) {
			return { value: k, label: operators[ k ].label };
		} );
		var opSel = selectEl( opOptions, cond.operator, function ( e ) {
			cond.operator = e.target.value;
			renderModalBody();
			scheduleSave();
		}, null, 'rkwc-select rkwc-cond__op' );

		var valueControl = renderValueControl( cond, field, type );

		var removeBtn = el( 'button', { type: 'button', 'class': 'button-link rkwc-cond__del', text: '✕', title: i18n.remove || 'Remove', onclick: function () {
			rule.conditions.splice( ci, 1 );
			renderModalBody();
			scheduleSave();
		} } );

		// The field's hint rides under the field select, inside its own cell.
		var fieldCell = el( 'td', { 'class': 'rkwc-cond-cell rkwc-cond-cell--field' }, [ fieldSel ] );
		if ( field && field.hint ) {
			fieldCell.appendChild( el( 'p', { 'class': 'description rkwc-cond__hint', text: field.hint } ) );
		}

		return el( 'tr', { 'class': 'rkwc-cond-row' }, [
			fieldCell,
			el( 'td', { 'class': 'rkwc-cond-cell rkwc-cond-cell--op' }, [ opSel ] ),
			el( 'td', { 'class': 'rkwc-cond-cell rkwc-cond-cell--val' }, [ valueControl ] ),
			el( 'td', { 'class': 'rkwc-cond-cell rkwc-cond-cell--act' }, [ removeBtn ] )
		] );
	}

	function renderValueControl( cond, field, type ) {
		if ( ! opNeedsValue( cond.operator ) ) {
			return el( 'span', { 'class': 'rkwc-cond__novalue', text: '' } );
		}

		if ( field && field.options ) {
			return selectEl( field.options, cond.value, function ( e ) {
				cond.value = e.target.value;
				scheduleSave();
			}, i18n.selectField || '—', 'rkwc-select rkwc-cond__value' );
		}

		if ( 'money' === type || 'number' === type ) {
			var num = el( 'input', {
				type: 'number',
				step: 'money' === type ? '0.01' : '1',
				'class': 'rkwc-cond__value rkwc-cond__value--num',
				value: cond.value,
				placeholder: field && field.example ? field.example : '0'
			} );
			num.addEventListener( 'input', function () {
				cond.value = num.value;
				scheduleSave();
			} );
			if ( 'money' === type ) {
				return el( 'span', { 'class': 'rkwc-money' }, [ el( 'span', { 'class': 'rkwc-money__sym', text: rkwcCurrency() } ), num ] );
			}
			return num;
		}

		var txt = el( 'input', {
			type: 'text',
			'class': 'rkwc-cond__value',
			value: cond.value,
			placeholder: field && field.example ? field.example : ''
		} );
		txt.addEventListener( 'input', function () {
			cond.value = txt.value;
			scheduleSave();
		} );
		return txt;
	}

	function rkwcCurrency() {
		return '$';
	}

	/* ── Test a rule against a recent order ───────────────────────────── */
	function testRule( rule, resultEl, btn ) {
		var original = btn.textContent;
		btn.disabled = true;
		btn.textContent = i18n.testing || 'Testing…';
		resultEl.innerHTML = '';

		var body = new URLSearchParams();
		body.append( 'action', 'rkwc_test_rule' );
		body.append( '_wpnonce', R.testNonce );
		body.append( 'rule', JSON.stringify( rule ) );

		fetch( R.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			if ( ! res || ! res.success ) {
				resultEl.appendChild( el( 'p', { 'class': 'rkwc-test--err', text: ( res && res.data && res.data.message ) || i18n.unknown || 'Error' } ) );
				return;
			}
			if ( ! res.data.hasOrder ) {
				resultEl.appendChild( el( 'p', { 'class': 'description', text: i18n.testNoOrder || 'No recent order found to test against.' } ) );
				return;
			}
			renderTestResult( res.data, resultEl );
		} ).catch( function ( err ) {
			resultEl.appendChild( el( 'p', { 'class': 'rkwc-test--err', text: ( err && err.message ) || 'Error' } ) );
		} ).then( function () {
			btn.disabled = false;
			btn.textContent = original;
		} );
	}

	function renderTestResult( data, resultEl ) {
		var head = el( 'p', { 'class': data.matched ? 'rkwc-test--yes' : 'rkwc-test--no' }, [
			( data.matched ? ( i18n.testWouldPrint || 'This rule WOULD print' ) : ( i18n.testWouldNot || 'This rule would NOT print' ) ) + ' (order ' + data.orderNumber + ')'
		] );
		resultEl.appendChild( head );

		if ( data.conditions && data.conditions.length ) {
			var ul = el( 'ul', { 'class': 'rkwc-test__list' } );
			data.conditions.forEach( function ( c ) {
				var field = fieldsById[ c.field ];
				var opLabel = operators[ c.operator ] ? operators[ c.operator ].label : c.operator;
				ul.appendChild( el( 'li', { 'class': c.passed ? 'is-pass' : 'is-fail' }, [
					( c.passed ? '✓ ' : '✕ ' ) + ( field ? field.label : c.field ) + ' ' + opLabel + ' ' + c.value +
					'  (actual: ' + ( c.actual === '' ? '—' : c.actual ) + ')'
				] ) );
			} );
			resultEl.appendChild( ul );
		}
	}

	/* ── Test print a single rule's destination ───────────────────────── */
	function testPrintRule( rule, btn, msgEl ) {
		var original = btn.textContent;
		btn.disabled = true;
		btn.textContent = i18n.testSending || 'Sending…';
		if ( msgEl ) {
			msgEl.textContent = '';
			msgEl.className = 'rkwc-testmsg';
		}

		var body = new URLSearchParams();
		body.append( 'action', 'rkwc_test_print' );
		body.append( '_wpnonce', R.testPrintNonce );
		body.append( 'rule', JSON.stringify( rule ) );

		fetch( R.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			if ( res && res.success ) {
				var ms = ( res.data && typeof res.data.elapsedMs === 'number' ) ? res.data.elapsedMs : null;
				if ( msgEl ) {
					msgEl.textContent = ( i18n.testSent || 'Sent ✓' ) + ( ms != null ? ' (' + ms + ' ms)' : '' );
					msgEl.className = 'rkwc-testmsg is-ok';
				}
			} else {
				var m = ( res && res.data && res.data.message ) ? res.data.message : 'Error';
				if ( msgEl ) {
					msgEl.textContent = ( i18n.testFailed || 'Failed:' ) + ' ' + m;
					msgEl.className = 'rkwc-testmsg is-bad';
				}
			}
		} ).catch( function ( err ) {
			if ( msgEl ) {
				msgEl.textContent = ( i18n.testFailed || 'Failed:' ) + ' ' + ( ( err && err.message ) || '' );
				msgEl.className = 'rkwc-testmsg is-bad';
			}
		} ).then( function () {
			btn.disabled = false;
			btn.textContent = original;
		} );
	}

	/* ── Connect / Refresh lists ──────────────────────────────────────── */
	function refreshLists( ev ) {
		var L = window.rkwcLists;
		if ( ! L ) {
			return;
		}
		var keyInput  = document.getElementById( 'rkwc_api_key' );
		var baseInput = document.getElementById( 'rkwc_api_base' );
		var key = keyInput ? keyInput.value.trim() : '';
		if ( ! key ) {
			if ( lastConnect ) {
				lastConnect.textContent = L.noKey;
				lastConnect.style.color = '#d63638';
			}
			return;
		}

		var trigger = ev && ev.target ? ev.target : null;
		if ( trigger ) {
			trigger.disabled = true;
		}
		if ( lastConnect ) {
			lastConnect.textContent = L.refreshing;
			lastConnect.style.color = '';
		}

		var body = new URLSearchParams();
		body.append( 'action', 'rkwc_load_lists' );
		body.append( '_wpnonce', L.nonce );
		body.append( 'api_key', key );
		if ( baseInput ) {
			body.append( 'api_base', baseInput.value.trim() );
		}

		fetch( L.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			if ( res && res.success ) {
				var before = JSON.stringify( [ lists.bridges, lists.printers, lists.templates ] );
				lists.bridges = res.data.bridges || [];
				lists.printers = res.data.printers || [];
				lists.templates = res.data.templates || [];
				render();
				updateHealth();
				// If the editor is open and something actually changed (a rename,
				// a new printer), rebuild its dropdowns; skip the rebuild when
				// nothing changed so we never yank focus for no reason.
				if ( editing && before !== JSON.stringify( [ lists.bridges, lists.printers, lists.templates ] ) ) {
					renderModalBody();
					refreshModalLive();
				}
				if ( lastConnect ) {
					lastConnect.textContent = L.connected || L.refreshed;
					lastConnect.style.color = '#008a20';
				}
			} else if ( lastConnect ) {
				lastConnect.textContent = L.failed + ' ' + ( ( res && res.data && res.data.message ) || L.unknown );
				lastConnect.style.color = '#d63638';
			}
		} ).catch( function ( err ) {
			if ( lastConnect ) {
				lastConnect.textContent = L.failed + ' ' + ( err && err.message ? err.message : L.unknown );
				lastConnect.style.color = '#d63638';
			}
		} ).then( function () {
			if ( trigger ) {
				trigger.disabled = false;
			}
		} );
	}

	// Wire the Connection card's Connect button to load lists + re-render.
	var connectBtn = document.getElementById( 'rkwc-connect-btn' );
	if ( connectBtn ) {
		connectBtn.addEventListener( 'click', function ( e ) {
			refreshLists( e );
		} );
	}

	// Live status updates: refresh the table chips + the open modal.
	document.addEventListener( 'rkwc:live', function () {
		updateHealth();
		refreshModalLive();
	} );

	render();
	updateHealth();
} )();
