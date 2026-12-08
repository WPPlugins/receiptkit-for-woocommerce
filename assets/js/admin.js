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

/* ─────────────────────────────── Settings tab links ───────────────────────── */
// Links that used to open the Settings dialog now go to the Settings tab
// (#settings, or ?tab=settings without JavaScript). data-rkwc-open-settings="key"
// also opens the manual key field and focuses it.
( function () {
	'use strict';

	var tabBtn = document.getElementById( 'rkwc-tabbtn-settings' );
	if ( ! tabBtn ) {
		return;
	}
	Array.prototype.forEach.call( document.querySelectorAll( '[data-rkwc-open-settings]' ), function ( link ) {
		link.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			tabBtn.click();
			if ( 'key' === link.getAttribute( 'data-rkwc-open-settings' ) ) {
				var details = document.getElementById( 'rkwc-manual-key' );
				if ( details ) {
					details.open = true;
				}
				var input = document.getElementById( 'rkwc_api_key' );
				if ( input ) {
					input.focus();
				}
			}
		} );
	} );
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
			when = i18n.whenManual || 'Manual (order action)';
		} else if ( 'status_changed' === rule.event ) {
			when = ( i18n.whenStatus || 'Order → %s' ).replace( '%s', labelFor( catalog.statuses || [], rule.status ) );
		} else if ( 'refunded' === rule.event ) {
			when = i18n.whenRefunded || 'Order refunded';
		} else {
			when = i18n.whenCreated || 'New order placed';
		}
		if ( rule.conditions && rule.conditions.length ) {
			when += ' · ' + ( i18n.conditionCount || 'Conditions: %d' ).replace( '%d', String( rule.conditions.length ) );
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
				detail: i18n.templateMissingNote || 'This template isn’t available in your ReceiptKit account (archived, deleted, or from another account, e.g. settings copied from a test site). Orders for this rule may not print: choose a current template.'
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
			el( 'button', { type: 'button', 'class': 'button rkwc-refresh-lists', text: '↻', title: i18n.refreshLists || 'Refresh lists', 'aria-label': i18n.refreshLists || 'Refresh lists', onclick: refreshLists } ),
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
				: el( 'button', { type: 'button', 'class': 'button-link rkwc-rulelink is-untitled', text: i18n.untitledRule || '(untitled rule)', onclick: function () { openModal( rule, false ); } } )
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

		// Actions. "Preview / Print" opens the sample print page in a new tab with
		// the receipt and printer prefilled from the rule ("This computer" when the
		// rule has no printer). That page has the same choices and the Print button.
		var testMsg = el( 'span', { 'class': 'rkwc-testmsg' } );
		var previewPrintBtn = el( 'button', {
			type: 'button',
			'class': 'button button-small rkwc-act-preview',
			text: i18n.previewPrint || 'Preview / Print',
			title: i18n.previewPrintTip || '',
			disabled: ( R.browserPrintUrl && ( R.templates || [] ).length ) ? false : 'disabled',
			onclick: function () {
				window.open( sampleUrl( samplePrefill( rule ) ), '_blank', 'noopener' );
			}
		} );

		var actions = el( 'td', { 'class': 'rkwc-cell-actions' }, [
			el( 'div', { 'class': 'rkwc-rowbtns' }, [
				previewPrintBtn,
				el( 'button', { type: 'button', 'class': 'button button-small rkwc-act-edit', text: i18n.edit || 'Edit', onclick: function () { openModal( rule, false ); } } ),
				el( 'button', { type: 'button', 'class': 'button-link rkwc-act-dup', text: i18n.duplicate || 'Duplicate', onclick: function () {
					var copy = JSON.parse( JSON.stringify( rule ) );
					copy.id = uid( 'rule' );
					copy.name = ( i18n.copyName || '%s (copy)' ).replace( '%s', rule.name || i18n.colRule || 'Rule' );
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

		var closeBtn = el( 'button', { type: 'button', 'class': 'rkwc-modal__close', 'aria-label': i18n.close || 'Close', text: '✕', onclick: closeModal } );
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
		var nameInput = el( 'input', { type: 'text', 'class': 'regular-text rkwc-modal__name', value: rule.name, placeholder: i18n.ruleNamePlaceholder || 'e.g. Order receipt' } );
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
		if ( 'created' === rule.event ) {
			modalBody.appendChild( el( 'p', { 'class': 'description rkwc-when__hint', text: i18n.createdHint || 'Prints when the order is placed, before payment is confirmed. Use it when orders stay “Pending payment”, such as pay on delivery or at pickup. For card payments, choose “Order status changes” to Processing so only paid orders print.' } ) );
		}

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
		var testBtn = el( 'button', { type: 'button', 'class': 'button rkwc-modal__test', text: i18n.testRecent || 'Test against a recent order', onclick: function ( e ) { testRule( rule, testResult, e.target ); } } );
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
				text: i18n.templateMissingNote || 'This template isn’t available in your ReceiptKit account (archived, deleted, or from another account, e.g. settings copied from a test site). Orders for this rule may not print: choose a current template.' } ) );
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
			lead = i18n.noCondCreated || 'This rule prints every new order once, as soon as it is placed.';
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
			resultEl.appendChild( el( 'p', { 'class': 'rkwc-test--err', text: ( err && err.message ) || i18n.error || 'Error' } ) );
		} ).then( function () {
			btn.disabled = false;
			btn.textContent = original;
		} );
	}

	function renderTestResult( data, resultEl ) {
		var head = el( 'p', { 'class': data.matched ? 'rkwc-test--yes' : 'rkwc-test--no' }, [
			( data.matched ? ( i18n.testWouldPrint || 'This rule WOULD print for the tested order.' ) : ( i18n.testWouldNot || 'This rule would NOT print for the tested order.' ) ) + ' ' + ( i18n.testedOrder || '(order %s)' ).replace( '%s', data.orderNumber )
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

	/* ── Sample print page: receipt + printer prefilled from a rule ─────── */
	function samplePrefill( rule ) {
		var templates = R.templates || [];
		var printers  = R.printers || [];
		var templateId = rule.template_id || ( templates[ 0 ] ? templates[ 0 ].value : '' );
		var printer = 'browser';
		if ( rule.printer_endpoint ) {
			for ( var i = 0; i < printers.length; i++ ) {
				if ( printers[ i ].value === rule.printer_endpoint ) {
					printer = rule.printer_endpoint;
					break;
				}
			}
		}
		return { templateId: templateId, printer: printer };
	}

	function sampleUrl( sel ) {
		var u = R.browserPrintUrl || '';
		var sep = u.indexOf( '?' ) === -1 ? '?' : '&';
		return u + sep + 'template=' + encodeURIComponent( sel.templateId ) + '&printer=' + encodeURIComponent( sel.printer );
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

/* ──────────────────────── Extra order fields picker ───────────────────────── */
// Settings: Extra order fields and Custom item fields as chip pickers. The
// textarea ("meta_key | Label" per line) stays the form field; the chips and
// the "Add a field" list edit it. Without JS the textarea shows instead.
( function () {
	'use strict';

	var pickers = document.querySelectorAll( '[data-rkwc-fieldpick]' );
	if ( ! pickers.length ) {
		return;
	}

	// The PHP mapper's naming (RKWC_Order_Mapper::camelize_meta_key /
	// humanize_meta_key / item_field_specs): ASCII case only, like PHP.
	var lower = function ( s ) {
		return s.replace( /[A-Z]/g, function ( c ) {
			return c.toLowerCase();
		} );
	};
	var ucfirst = function ( s ) {
		return s.charAt( 0 ).replace( /[a-z]/, function ( c ) {
			return c.toUpperCase();
		} ) + s.slice( 1 );
	};
	var words = function ( key ) {
		return String( key ).replace( /^[_\- \t]+|[_\- \t]+$/g, '' ).split( /[_\-\s]+/ ).filter( function ( w ) {
			return w !== '';
		} );
	};
	var camelize = function ( key ) {
		var w = words( key );
		if ( ! w.length ) {
			return '';
		}
		return lower( w[ 0 ] ) + w.slice( 1 ).map( function ( x ) {
			return ucfirst( lower( x ) );
		} ).join( '' );
	};
	var humanize = function ( key ) {
		return words( key ).map( ucfirst ).join( ' ' );
	};
	var bareItemKey = function ( key ) {
		return key.replace( /^(attribute_)?(pa_)?/i, '' ).replace( /^_+/, '' );
	};
	var RESERVED = [ 'name', 'sku', 'qty', 'price', 'total', 'priceInclTax', 'totalInclTax', 'meta', 'variant', 'id', 'title' ];

	var fmt = function ( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( str || '' ).replace( /%(?:(\d+)\$)?[sd]/g, function ( m, n ) {
			var v = n ? args[ parseInt( n, 10 ) - 1 ] : args[ i++ ];
			return v === undefined ? '' : String( v );
		} );
	};
	var parse = function ( json, fallback ) {
		try {
			var v = JSON.parse( json || '' );
			return v && typeof v === 'object' ? v : fallback;
		} catch ( e ) {
			return fallback;
		}
	};
	var el = function ( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( text !== undefined ) {
			n.textContent = text;
		}
		return n;
	};

	Array.prototype.forEach.call( pickers, function ( root ) {
		var item = root.getAttribute( 'data-rkwc-fieldpick' ) === 'item';
		var t = parse( root.getAttribute( 'data-i18n' ), {} );
		var suggestions = parse( root.getAttribute( 'data-suggestions' ), [] );
		var total = parseInt( root.getAttribute( 'data-total' ), 10 ) || 0;
		var source = root.querySelector( '.rkwc-fieldpick__source' );
		var ui = root.querySelector( '.rkwc-fieldpick__ui' );
		if ( ! source || ! ui || ! Array.isArray( suggestions ) ) {
			return;
		}
		var chipsEl = ui.querySelector( '.rkwc-fieldpick__chips' );
		var noneEl = ui.querySelector( '.rkwc-fieldpick__none' );
		var suggestEl = ui.querySelector( '.rkwc-fieldpick__suggest' );
		var noSuggestEl = ui.querySelector( '.rkwc-fieldpick__nosuggest' );
		var filterEl = ui.querySelector( '.rkwc-fieldpick__filter' );
		var manualKey = ui.querySelector( '.rkwc-fieldpick__manualkey' );
		var manualAdd = ui.querySelector( '.rkwc-fieldpick__manualadd' );
		var status = ui.querySelector( '[data-rkwc-fieldpick-status]' );

		// The frow label named the textarea; now it names the chip list.
		var label = document.querySelector( 'label[for="' + source.id + '"]' );
		if ( label ) {
			label.removeAttribute( 'for' );
		}
		source.hidden = true;
		ui.hidden = false;

		// [{ key, label }] from the textarea lines.
		var read = function () {
			var seen = {};
			return source.value.split( /\r?\n/ ).map( function ( line ) {
				var at = line.indexOf( '|' );
				var key = ( at < 0 ? line : line.slice( 0, at ) ).trim();
				return { key: key, label: at < 0 ? '' : line.slice( at + 1 ).trim() };
			} ).filter( function ( f ) {
				if ( f.key === '' || seen[ f.key ] ) {
					return false;
				}
				seen[ f.key ] = true;
				return true;
			} );
		};
		var fields = read();
		var write = function () {
			source.value = fields.map( function ( f ) {
				return f.label !== '' ? f.key + ' | ' + f.label : f.key;
			} ).join( '\n' );
			source.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		};
		var has = function ( key ) {
			return fields.some( function ( f ) {
				return f.key === key;
			} );
		};
		var fieldName = function ( key ) {
			return camelize( item ? bareItemKey( key ) : key );
		};
		var defaultLabel = function ( key ) {
			return humanize( item ? bareItemKey( key ) : key );
		};
		var shownLabel = function ( f ) {
			return f.label !== '' ? f.label : defaultLabel( f.key );
		};
		var announce = function ( msg ) {
			if ( status ) {
				status.textContent = msg;
			}
		};

		var renderChips = function ( focusKey, focusWhat ) {
			chipsEl.textContent = '';
			var used = {};
			fields.forEach( function ( f ) {
				var name = fieldName( f.key );
				var warn = '';
				if ( item && RESERVED.indexOf( name ) >= 0 ) {
					warn = t.reserved;
				} else if ( name !== '' && used[ name ] ) {
					warn = t.duplicate;
				}
				used[ name ] = true;
				var shown = shownLabel( f );

				var li = el( 'li', 'rkwc-chip' + ( warn ? ' rkwc-chip--warn' : '' ) );
				li.setAttribute( 'data-key', f.key );
				li.title = fmt( t.key, f.key ) + ( warn ? '\n' + warn : '' );

				var edit = el( 'button', 'rkwc-chip__label' );
				edit.type = 'button';
				edit.setAttribute( 'aria-label', fmt( t.edit, shown ) );
				edit.appendChild( el( 'span', 'rkwc-chip__text', shown ) );
				var pencil = el( 'span', 'rkwc-chip__pencil dashicons dashicons-edit' );
				pencil.setAttribute( 'aria-hidden', 'true' );
				edit.appendChild( pencil );
				edit.addEventListener( 'click', function () {
					startEdit( li, f );
				} );
				li.appendChild( edit );

				li.appendChild( el( 'code', 'rkwc-chip__field', name !== '' ? '{{' + ( item ? 'items.' : '' ) + name + '}}' : '' ) );
				if ( warn ) {
					li.appendChild( el( 'span', 'rkwc-chip__warn', warn ) );
				}

				var remove = el( 'button', 'rkwc-chip__remove' );
				remove.type = 'button';
				remove.setAttribute( 'aria-label', fmt( t.remove, shown ) );
				remove.appendChild( el( 'span', '', '×' ) ).setAttribute( 'aria-hidden', 'true' );
				remove.addEventListener( 'click', function () {
					var at = fields.indexOf( f );
					fields.splice( at, 1 );
					write();
					render();
					announce( fmt( t.removed, shown ) );
					// Keep focus in the list: the next chip's remove, else the filter/list.
					var next = chipsEl.querySelectorAll( '.rkwc-chip__remove' )[ Math.min( at, fields.length - 1 ) ];
					( next || filterEl && ! filterEl.hidden && filterEl || suggestEl.querySelector( 'button' ) || manualKey ).focus();
				} );
				li.appendChild( remove );
				chipsEl.appendChild( li );

				if ( focusKey === f.key ) {
					( focusWhat === 'remove' ? remove : edit ).focus();
				}
			} );
			noneEl.hidden = fields.length > 0;
		};

		var startEdit = function ( li, f ) {
			var edit = li.querySelector( '.rkwc-chip__label' );
			var input = el( 'input', 'rkwc-chip__input' );
			input.type = 'text';
			input.value = f.label;
			input.placeholder = defaultLabel( f.key );
			input.setAttribute( 'aria-label', fmt( t.labelFor, f.key ) );
			input.title = t.labelHint || '';
			input.size = Math.max( 8, Math.min( 30, ( f.label || input.placeholder ).length + 2 ) );
			var done = false;
			var finish = function ( save ) {
				if ( done ) {
					return;
				}
				done = true;
				if ( save ) {
					var v = input.value.replace( /[\r\n|]+/g, ' ' ).trim();
					// The default label needs no "| Label".
					f.label = v === defaultLabel( f.key ) ? '' : v;
					write();
				}
				renderChips( f.key, 'edit' );
			};
			input.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' ) {
					e.preventDefault();
					finish( true );
				} else if ( e.key === 'Escape' ) {
					e.preventDefault();
					finish( false );
				}
			} );
			input.addEventListener( 'blur', function () {
				finish( true );
			} );
			li.replaceChild( input, edit );
			input.focus();
			input.select();
		};

		var renderSuggestions = function () {
			suggestEl.textContent = '';
			var q = filterEl ? filterEl.value.trim().toLowerCase() : '';
			var open = suggestions.filter( function ( s ) {
				return s && s.key && ! has( s.key );
			} );
			if ( filterEl ) {
				filterEl.hidden = open.length <= 8 && q === '';
			}
			var shown = open.filter( function ( s ) {
				return q === '' || ( s.label + ' ' + s.key ).toLowerCase().indexOf( q ) >= 0;
			} );
			shown.forEach( function ( s ) {
				var b = el( 'button', 'rkwc-chip rkwc-chip--add' );
				b.type = 'button';
				b.setAttribute( 'aria-label', fmt( t.add, s.label + ' (' + s.key + ')' ) );
				var tip = [];
				if ( s.example ) {
					tip.push( fmt( t.example, s.example ) );
				}
				tip.push( s.count > 0 ? fmt( t.onRecent, s.count, total ) : t.notOrdered );
				b.title = tip.join( ' · ' );
				var plus = el( 'span', 'rkwc-chip__plus', '+' );
				plus.setAttribute( 'aria-hidden', 'true' );
				b.appendChild( plus );
				b.appendChild( el( 'span', 'rkwc-chip__text', s.label ) );
				if ( s.label !== s.key ) {
					b.appendChild( el( 'span', 'rkwc-chip__key', s.key ) );
				}
				b.addEventListener( 'click', function () {
					var at = Array.prototype.indexOf.call( suggestEl.children, b );
					addField( s.key, s.label );
					// Stay in the list, on the next field to add; else on the new chip.
					var left = suggestEl.querySelectorAll( 'button' );
					var next = left[ Math.min( at, left.length - 1 ) ];
					if ( next && ! suggestEl.hidden ) {
						next.focus();
					} else {
						var chips = chipsEl.querySelectorAll( '.rkwc-chip__remove' );
						if ( chips.length ) {
							chips[ chips.length - 1 ].focus();
						}
					}
				} );
				suggestEl.appendChild( b );
			} );
			if ( noSuggestEl ) {
				if ( ! suggestions.length ) {
					noSuggestEl.hidden = false;
				} else {
					noSuggestEl.hidden = shown.length > 0;
					noSuggestEl.textContent = open.length ? t.noMatch : t.allAdded;
				}
			}
			suggestEl.hidden = ! shown.length;
		};

		var render = function ( focusKey, focusWhat ) {
			renderChips( focusKey, focusWhat );
			renderSuggestions();
		};

		var addField = function ( key, lbl ) {
			key = String( key || '' ).replace( /[\r\n|]+/g, ' ' ).trim();
			if ( key === '' ) {
				return false;
			}
			lbl = String( lbl || '' ).trim();
			if ( ! has( key ) ) {
				fields.push( { key: key, label: lbl === defaultLabel( key ) ? '' : lbl } );
				write();
			}
			render();
			announce( fmt( t.added, lbl || defaultLabel( key ) ) );
			return true;
		};

		if ( filterEl ) {
			filterEl.addEventListener( 'input', renderSuggestions );
			filterEl.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' ) {
					e.preventDefault(); // Not the settings form.
					var first = suggestEl.querySelector( 'button' );
					if ( first ) {
						first.click();
					}
				}
			} );
		}
		if ( manualKey && manualAdd ) {
			var addManual = function () {
				if ( addField( manualKey.value, '' ) ) {
					manualKey.value = '';
				}
			};
			manualAdd.addEventListener( 'click', addManual );
			manualKey.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' ) {
					e.preventDefault();
					addManual();
				}
			} );
		}

		render();
	} );
} )();

// Line items: "Don’t repeat options already in the product name" doesn't
// apply while variations go in their own Variant field (the name has none).
( function () {
	'use strict';

	var variant = document.getElementById( 'rkwc_variant_field' );
	var row = document.getElementById( 'rkwc_hide_name_options_row' );
	if ( ! variant || ! row ) {
		return;
	}
	var note = row.querySelector( '.rkwc-variant-note' );
	var sync = function () {
		row.classList.toggle( 'rkwc-frow--muted', variant.checked );
		if ( note ) {
			note.hidden = ! variant.checked;
		}
	};
	variant.addEventListener( 'change', sync );
	sync();
} )();
