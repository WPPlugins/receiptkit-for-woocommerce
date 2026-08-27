/**
 * ReceiptKit for WooCommerce — live device status.
 *
 * One browser MQTT-over-WSS connection to AWS IoT Core (the same push/LWT
 * mechanism the ReceiptKit dashboard uses), authenticated with the org's PUBLIC
 * key. It:
 *
 *   1. maintains a shared live-status store on window.RKWCLive (bridge presence
 *      + per-printer health), so other modules (the rules table + rule editor in
 *      admin.js) can show live health without opening their own connection;
 *   2. renders the "Devices" overview panel (#rkwc-devices) — every bridge and
 *      its printers with a live status dot;
 *   3. dispatches a `rkwc:live` event on document whenever anything changes.
 *
 * Config comes from window.rkwcLive (localized by class-rk-bridge-status.php).
 *
 * Remove assets/js/bridge-status.js + the enqueue in class-rk-bridge-status.php
 * to disable the live-status feature.
 */
( function () {
	'use strict';

	var cfg = window.rkwcLive;
	if ( ! cfg || ! window.mqtt ) {
		return;
	}
	var i18n = cfg.i18n || {};

	function normMac( s ) {
		if ( ! s ) {
			return '';
		}
		return String( s ).toLowerCase().replace( /^tcp:/, '' ).replace( /^usb:/, '' ).replace( /[^0-9a-f]/g, '' );
	}

	// How long after our MQTT link is up we wait for a bridge to announce itself
	// (retained presence, status, or a discover/poll reply) before calling it offline.
	var SETTLE_MS = 8000;

	/* ── Shared live-status store ─────────────────────────────────────────── */
	var Live = window.RKWCLive = {
		connected: false,
		settled: false,       // true once the post-connect grace window has elapsed
		presence: {},        // bridgeId -> bool
		statusByBridge: {},   // bridgeId -> last status message (has printers[])

		/**
		 * Is a bridge online? true / false / undefined (not heard from yet).
		 */
		bridgeOnline: function ( bid ) {
			if ( ! bid ) {
				return undefined;
			}
			if ( this.presence.hasOwnProperty( bid ) ) {
				return this.presence[ bid ];
			}
			if ( this.statusByBridge[ bid ] ) {
				return true;
			}
			// Our link is up and the grace window passed, yet this bridge has never
			// announced itself (no retained presence, no status) → treat it as offline
			// instead of leaving it on "Checking…" forever.
			if ( this.connected && this.settled ) {
				return false;
			}
			return undefined;
		},

		/**
		 * Live health for one printer on one bridge.
		 * Returns { state, online, label } where state is one of:
		 *   'checking' | 'bridge_offline' | 'no_printer' |
		 *   'ready' | 'offline' | 'paper' | 'cover' | 'paperlow'.
		 */
		printerHealth: function ( bridgeId, endpoint ) {
			var online = this.bridgeOnline( bridgeId );
			if ( online === undefined ) {
				return { state: 'checking', online: false, label: i18n.checking || 'Checking…' };
			}
			if ( ! online ) {
				return { state: 'bridge_offline', online: false, label: i18n.bridgeOffline || 'Bridge offline' };
			}
			var st = this.statusByBridge[ bridgeId ];
			var target = normMac( endpoint );
			var printer = null;
			if ( st && st.printers ) {
				st.printers.forEach( function ( p ) {
					if ( ! target || normMac( p.mac ) === target ) {
						if ( ! printer || normMac( p.mac ) === target ) {
							printer = p;
						}
					}
				} );
			}
			if ( ! printer ) {
				return { state: 'no_printer', online: false, label: i18n.noPrinter || 'Printer not found' };
			}
			var ps = printer.status || {};
			if ( ! ps.online ) {
				return { state: 'offline', online: false, label: i18n.printerOffline || 'Not responding' };
			}
			if ( ps.paperEmpty ) {
				return { state: 'paper', online: true, label: i18n.paperEmpty || 'Out of paper' };
			}
			if ( ps.coverOpen ) {
				return { state: 'cover', online: true, label: i18n.coverOpen || 'Cover open' };
			}
			if ( ps.paperNearEnd || ps.paperLow ) {
				return { state: 'paperlow', online: true, label: i18n.paperLow || 'Paper low' };
			}
			return { state: 'ready', online: true, label: i18n.ready || 'Ready' };
		}
	};

	function announce() {
		try {
			document.dispatchEvent( new CustomEvent( 'rkwc:live' ) );
		} catch ( e ) {
			// Old browsers: fall back to a plain event.
			var ev = document.createEvent( 'Event' );
			ev.initEvent( 'rkwc:live', true, true );
			document.dispatchEvent( ev );
		}
	}

	/* ── Devices overview panel (#rkwc-devices) ───────────────────────────── */
	var panel = document.getElementById( 'rkwc-devices' );

	// Colour per health state.
	var COLORS = {
		checking: '#9ca3af', bridge_offline: '#ef4444', no_printer: '#f59e0b',
		offline: '#ef4444', paper: '#ef4444', cover: '#ef4444', paperlow: '#f59e0b', ready: '#22c55e'
	};

	function elt( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( text != null ) {
			n.textContent = text;
		}
		return n;
	}

	function bridgeLabel( bid ) {
		var found = ( cfg.bridges || [] ).filter( function ( b ) { return b.value === bid; } )[ 0 ];
		if ( found ) {
			return found.label;
		}
		var st = Live.statusByBridge[ bid ];
		return ( st && st.name ) ? st.name : bid;
	}

	function printersForBridge( bid ) {
		return ( cfg.printers || [] ).filter( function ( p ) { return p.bridgeId === bid; } );
	}

	function renderPanel() {
		if ( ! panel ) {
			return;
		}
		panel.innerHTML = '';

		var bridges = ( cfg.bridges || [] ).slice();
		// Include any bridge we've heard from that isn't in the config list.
		Object.keys( Live.statusByBridge ).concat( Object.keys( Live.presence ) ).forEach( function ( bid ) {
			if ( ! bridges.some( function ( b ) { return b.value === bid; } ) ) {
				bridges.push( { value: bid, label: bridgeLabel( bid ) } );
			}
		} );

		if ( ! bridges.length ) {
			panel.appendChild( elt( 'p', 'rkwc-devices__empty description', i18n.noBridges || 'No bridges found on this account yet. Install the Receipt Bridge next to your printer.' ) );
			return;
		}

		bridges.forEach( function ( b ) {
			var online = Live.bridgeOnline( b.value );
			var card = elt( 'div', 'rkwc-device' );

			var head = elt( 'div', 'rkwc-device__head' );
			var dotState = online === undefined ? 'checking' : ( online ? 'ready' : 'bridge_offline' );
			var dot = elt( 'span', 'rkwc-dot' );
			dot.style.background = COLORS[ dotState ];
			head.appendChild( dot );
			head.appendChild( elt( 'span', 'rkwc-device__name', b.label ) );
			var stateText = online === undefined ? ( i18n.checking || 'Checking…' ) : ( online ? ( i18n.bridgeOnline || 'Online' ) : ( i18n.bridgeOffline || 'Offline' ) );
			head.appendChild( elt( 'span', 'rkwc-device__state rkwc-device__state--' + dotState, stateText ) );
			card.appendChild( head );

			var printers = printersForBridge( b.value );
			var list = elt( 'ul', 'rkwc-device__printers' );
			if ( ! printers.length ) {
				list.appendChild( elt( 'li', 'rkwc-device__printer rkwc-device__printer--none description', i18n.noPrinters || 'No printers registered on this bridge.' ) );
			} else {
				printers.forEach( function ( p ) {
					var h = Live.printerHealth( b.value, p.value );
					var li = elt( 'li', 'rkwc-device__printer' );
					var pdot = elt( 'span', 'rkwc-dot rkwc-dot--sm' );
					pdot.style.background = COLORS[ h.state ] || '#9ca3af';
					li.appendChild( pdot );
					li.appendChild( elt( 'span', 'rkwc-device__pname', p.label ) );
					li.appendChild( elt( 'span', 'rkwc-device__pstate', h.label ) );
					list.appendChild( li );
				} );
			}
			card.appendChild( list );
			panel.appendChild( card );
		} );
	}

	function update() {
		renderPanel();
		announce();
	}

	if ( panel ) {
		panel.innerHTML = '';
		panel.appendChild( elt( 'p', 'rkwc-devices__empty description', i18n.connecting || 'Connecting to your devices…' ) );
	}

	/* ── MQTT connection ──────────────────────────────────────────────────── */
	var base     = 'receiptkit/org/' + cfg.orgId;
	var wsUrl    = 'wss://' + cfg.endpoint + '/mqtt?x-amz-customauthorizer-name=' + cfg.authorizer;
	var clientId = 'rkwc-' + Math.random().toString( 36 ).slice( 2 ) + '-' + Date.now().toString( 36 );

	var client = window.mqtt.connect( wsUrl, {
		protocol: 'wss',
		protocolVersion: 4,
		clean: true,
		clientId: clientId,
		username: cfg.orgId,
		password: cfg.key,
		connectTimeout: 15000,
		reconnectPeriod: 5000,
		keepalive: 60
	} );

	function bridgeIdFromTopic( topic ) {
		var parts = topic.split( '/' );
		var i = parts.indexOf( 'to-client' );
		return i >= 0 ? parts[ i + 1 ] : null;
	}

	function statusPoll( bid ) {
		if ( bid && client.connected ) {
			client.publish(
				base + '/to-bridge/' + bid + '/status-poll',
				JSON.stringify( { command: 'status-poll', requestPrinterStatus: true, timestamp: new Date().toISOString() } ),
				{ qos: 1 }
			);
		}
	}

	function discover() {
		if ( client.connected ) {
			client.publish( base + '/to-bridge/broadcast/discover', JSON.stringify( { type: 'discover', timestamp: new Date().toISOString() } ), { qos: 1 } );
		}
	}

	var settleTimer = null;

	// (Re)start the grace window: until it elapses, un-heard bridges read as
	// "Checking…"; after it, they read as offline. Reset whenever the link cycles.
	function scheduleSettle() {
		Live.settled = false;
		if ( settleTimer ) {
			clearTimeout( settleTimer );
		}
		settleTimer = setTimeout( function () {
			Live.settled = true;
			update();
		}, SETTLE_MS );
	}

	// The link went down/away — we can no longer judge a bridge, so fall back to
	// "Checking…" rather than wrongly reporting offline.
	function linkDown() {
		Live.connected = false;
		Live.settled = false;
		if ( settleTimer ) {
			clearTimeout( settleTimer );
			settleTimer = null;
		}
		update();
	}

	client.on( 'connect', function () {
		Live.connected = true;
		client.subscribe( base + '/to-client/+/presence', { qos: 1 } );
		client.subscribe( base + '/to-client/+/status', { qos: 1 } );
		discover();
		// Poll every known bridge for immediate printer status.
		( cfg.bridges || [] ).forEach( function ( b ) { statusPoll( b.value ); } );
		scheduleSettle();
		update();
	} );

	client.on( 'message', function ( topic, payload ) {
		var msg;
		try {
			msg = JSON.parse( payload.toString() );
		} catch ( e ) {
			return;
		}
		var bid = msg.bridgeId || bridgeIdFromTopic( topic );
		if ( ! bid ) {
			return;
		}

		if ( topic.indexOf( '/presence' ) !== -1 ) {
			Live.presence[ bid ] = !! msg.online;
			if ( msg.online && ! Live.statusByBridge[ bid ] ) {
				statusPoll( bid );
			}
		} else if ( topic.indexOf( '/status' ) !== -1 ) {
			Live.statusByBridge[ bid ] = msg;
			if ( typeof msg.online === 'boolean' ) {
				Live.presence[ bid ] = msg.online;
			}
		}
		update();
	} );

	client.on( 'reconnect', linkDown );
	client.on( 'offline', linkDown );
	client.on( 'close', linkDown );
	client.on( 'error', linkDown );

	var poll = setInterval( discover, 60000 );

	window.addEventListener( 'beforeunload', function () {
		clearInterval( poll );
		try {
			client.end( true );
		} catch ( e ) {}
	} );
} )();
