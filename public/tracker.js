/**
 * Lynbro Analytics tracker — privacy-first, self-hosted, dependency-free.
 *
 * Loads last (footer + defer) and starts heavy work inside requestIdleCallback,
 * so it never competes with rendering (0 CLS, no perf hit). Transport is
 * navigator.sendBeacon, flushed on a timer and on page hide.
 *
 * TWO LAYERS:
 *   ALWAYS-ON (anonymous, no consent, nothing stored on the device): pageview,
 *   referrer, screen, scroll depth, active time-on-page, aggregate clicks, funnel
 *   steps, lead goals (CTA clicks, phone/mail links, form starts) and aggregate
 *   form-field focus/abandon (never field values).
 *
 *   CONSENT-GATED (only after WP Consent API `statistics` is granted): the
 *   per-session journey timeline (ordered path), section attention and exit
 *   point. This richer layer only runs once consent is present; only then a
 *   random session token is kept in sessionStorage so the pages of one visit
 *   form one journey (removed when consent is withdrawn).
 *
 *   NOT COUNTED: browsers driven by automation (navigator.webdriver) send one
 *   "bot" beacon so the server can count them as filtered, and nothing else.
 *   A browser where the site owner pressed "Don't count this browser" (a
 *   localStorage flag the owner sets on their own device) sends nothing.
 *
 * @package LynbroAnalytics
 */
( function () {
	'use strict';

	var C = window.lynbroAnalyticsConfig;
	if ( ! C || ! C.restUrl ) {
		return;
	}

	// The site owner's own browser, opted out on request in Settings. Read only.
	try {
		if ( C.optOutKey && window.localStorage && '1' === window.localStorage.getItem( C.optOutKey ) ) {
			return;
		}
	} catch ( e0 ) {}

	var SID_KEY = 'lynbro_an_sid';

	var idle = window.requestIdleCallback || function ( fn ) { return setTimeout( fn, 1 ); };
	var queue = [];
	var seq = 0;
	var consent = false;          // statistics consent granted (journey layer)
	var sampled = true;           // whether this session is in the journey sample
	var path = location.pathname + location.search;
	var clicks = 0;
	var maxScroll = 0;
	var activeMs = 0;
	var sentScroll = 0;           // what this page view has already reported …
	var sentActive = 0;
	var reported = false;         // … and whether it has reported at all
	var lastActive = Date.now();
	var visible = ( document.visibilityState !== 'hidden' );
	var sid = null;

	/* --------------------------------------------------------------- send */

	function send() {
		if ( ! queue.length ) {
			return;
		}
		var batch = queue;
		queue = [];
		var payload = {
			consent: consent ? 1 : 0,
			sid: ( consent && sampled ) ? sid : null,
			lang: ( navigator.language || '' ).slice( 0, 8 ),
			events: batch
		};
		var url = C.nonce ? C.restUrl + ( C.restUrl.indexOf( '?' ) === -1 ? '?' : '&' ) + '_wpnonce=' + encodeURIComponent( C.nonce ) : C.restUrl;
		try {
			var blob = new Blob( [ JSON.stringify( payload ) ], { type: 'application/json' } );
			if ( navigator.sendBeacon && navigator.sendBeacon( url, blob ) ) {
				return;
			}
		} catch ( e ) {}
		// Fallback that survives unload.
		try {
			fetch( url, { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( payload ) } );
		} catch ( e2 ) {}
	}

	function push( ev ) {
		ev.seq = seq++;
		queue.push( ev );
		if ( queue.length >= ( C.flushEvery || 15 ) ) {
			send();
		}
	}

	/* ------------------------------------------------- always-on aggregate */

	function isEntry() {
		// A visit starts where the reader came from outside this site: no referrer,
		// or another host. Nothing is written to or read from the device (no cookie,
		// no localStorage, no sessionStorage), so this layer needs no consent.
		var r = document.referrer || '';
		if ( ! r ) {
			return true;
		}
		try {
			return new URL( r ).host !== location.host;
		} catch ( e ) {
			return true;
		}
	}

	function trackPageview( again ) {
		push( {
			t: 'pageview',
			u: path,
			r: document.referrer || '',
			s: ( screen && screen.width ) ? screen.width : 0,
			lang: ( navigator.language || '' ).slice( 0, 8 ),
			'new': ! again && isEntry() ? 1 : 0
		} );
		// Journey: first ordered step in the path.
		if ( consent && sampled ) {
			push( { t: 'view', u: path, l: ( document.title || '' ).slice( 0, 120 ) } );
		}
	}

	/*
	 * A page can be hidden and shown many times, and closing it fires both pagehide
	 * and visibilitychange. The first report of a page view is its sample; later
	 * ones carry only what was added since (m: 1), so the averages stay per page
	 * view instead of per tab switch.
	 */
	function flushEngagement( isUnload ) {
		bumpActive();
		var active = Math.round( activeMs / 1000 );
		if ( ! reported || maxScroll > sentScroll || active > sentActive || clicks ) {
			var ev = {
				t: 'engagement',
				u: path,
				sd: maxScroll - sentScroll,
				at: active - sentActive,
				c: clicks
			};
			if ( reported ) {
				ev.m = 1;
			}
			push( ev );
			reported = true;
			sentScroll = maxScroll;
			sentActive = active;
			clicks = 0;
		}
		if ( consent && sampled && isUnload ) {
			push( { t: 'exit', u: path, v: maxScroll } );
		}
	}

	/* scroll depth via sentinels (no scroll-event jank) */
	function initScroll() {
		if ( ! ( 'IntersectionObserver' in window ) ) {
			return;
		}
		var marks = [ 25, 50, 75, 100 ];
		var doc = document.documentElement;
		var io = new IntersectionObserver( function ( entries ) {
			entries.forEach( function ( en ) {
				if ( en.isIntersecting ) {
					var pct = parseInt( en.target.getAttribute( 'data-lan' ), 10 ) || 0;
					if ( pct > maxScroll ) {
						maxScroll = pct;
					}
				}
			} );
		} );
		// Positions come from the height of the page's own content (body.offsetHeight leaves out
		// absolutely positioned elements such as these markers). scrollHeight would include the
		// markers themselves: once the page got shorter after start-up, the 100 % marker sat below
		// the footer and stretched the page by an empty strip.
		var els = [];
		function place() {
			var h = Math.max( document.body.offsetHeight || 0, doc.clientHeight || 0, 1 );
			els.forEach( function ( el ) {
				var m = parseInt( el.getAttribute( 'data-lan' ), 10 );
				el.style.top = Math.max( 0, Math.round( h * ( m / 100 ) ) - 2 ) + 'px';
			} );
		}
		marks.forEach( function ( m ) {
			var el = document.createElement( 'span' );
			el.setAttribute( 'data-lan', m );
			el.setAttribute( 'aria-hidden', 'true' );
			el.style.cssText = 'position:absolute;left:0;width:1px;height:1px;pointer-events:none;';
			els.push( el );
			document.body.appendChild( el );
			io.observe( el );
		} );
		place();
		if ( 'ResizeObserver' in window ) {
			new ResizeObserver( place ).observe( document.body );
		} else {
			window.addEventListener( 'load', place );
		}
	}

	/* lead funnel goals: CTA clicks (data-lynbro-cta) and phone/mail links */
	function goal( name, label ) {
		push( { t: 'goal', g: name, l: String( label || '' ).slice( 0, 64 ) } );
	}

	/*
	 * Public API for other plugins on the page (Lynbro Booking Embed calls
	 * lynbroAnalytics.goal( 'booking_open', 'teraform' ), booking_close, booking_booked). Only goal names the
	 * server allows are stored (filter lynbro_analytics_client_goals); a
	 * submission is never taken from the browser.
	 */
	window.lynbroAnalytics = window.lynbroAnalytics || {};
	window.lynbroAnalytics.goal = function ( name, label ) {
		name = String( name || '' ).toLowerCase().replace( /[^a-z0-9_]/g, '' ).slice( 0, 32 );
		if ( name && 'form_submit' !== name && 'form_held' !== name ) {
			goal( name, label );
		}
	};

	function detectGoal( node ) {
		if ( ! node || ! node.closest ) {
			return;
		}
		var cta = node.closest( '[data-lynbro-cta]' );
		if ( cta ) {
			var to = cta.getAttribute( 'data-lynbro-cta-to' ) || '';
			goal( 'cta', cta.getAttribute( 'data-lynbro-cta' ) + ( to ? '|' + to : '' ) );
			return;
		}
		var a = node.closest( 'a[href^="tel:"],a[href^="mailto:"]' );
		if ( a ) {
			goal( 'contact', 0 === a.getAttribute( 'href' ).indexOf( 'tel:' ) ? 'phone' : 'mail' );
			return;
		}
		// File downloads by name, links to other websites by host. Counted, not
		// tied to anyone; the server drops hosts that belong to this site.
		var link = node.closest( 'a[href]' );
		if ( ! link ) {
			return;
		}
		var u;
		try {
			u = new URL( link.href, location.href );
		} catch ( e ) {
			return;
		}
		if ( 'http:' !== u.protocol && 'https:' !== u.protocol ) {
			return;
		}
		if ( /\.(pdf|zip|docx?|xlsx?|pptx?|odt|ods|odp|csv|txt|rtf|epub|mp3|mp4|mov|m4a|wav|dmg|exe|msi|apk|gz|rar|7z)$/i.test( u.pathname ) ) {
			var file = u.pathname.split( '/' ).pop();
			try {
				file = decodeURIComponent( file );
			} catch ( e1 ) {} // A bare "%" in a file name is not an encoding.
			goal( 'download', file.slice( -64 ) );
		} else if ( u.host !== location.host ) {
			goal( 'outbound', u.host.replace( /^www\./, '' ) );
		}
	}

	/* aggregate click counting (+ journey click when consented) */
	function initClicks() {
		document.addEventListener( 'click', function ( e ) {
			clicks++;
			detectGoal( e.target );
			if ( consent && sampled ) {
				var t = e.target;
				var label = ( t && ( t.id || ( t.getAttribute && t.getAttribute( 'data-lynbro-track' ) ) || ( t.textContent || '' ).trim().slice( 0, 60 ) ) ) || '';
				push( { t: 'click', u: path, l: String( label ).slice( 0, 120 ) } );
			}
			detectFunnel( 'click', e.target );
		}, { passive: true, capture: true } );
	}

	/* section attention via IntersectionObserver on [data-lynbro-track] */
	function initSections() {
		if ( ! ( 'IntersectionObserver' in window ) ) {
			return;
		}
		var nodes = document.querySelectorAll( '[data-lynbro-track]' );
		if ( ! nodes.length ) {
			return;
		}
		var io = new IntersectionObserver( function ( entries ) {
			entries.forEach( function ( en ) {
				if ( en.isIntersecting && consent && sampled ) {
					var name = en.target.getAttribute( 'data-lynbro-track' ) || 'section';
					push( { t: 'section', u: path, l: String( name ).slice( 0, 120 ) } );
					io.unobserve( en.target );
				}
			} );
		}, { threshold: 0.5 } );
		nodes.forEach( function ( n ) { io.observe( n ); } );
	}

	/* aggregate form-field focus/abandon (never values) */
	function initForms() {
		var touched = {};
		var started = {};
		function fid( el ) {
			var f = el.form;
			if ( f && f.getAttribute( 'data-form-id' ) ) {
				return 'lynbro-' + String( f.getAttribute( 'data-form-id' ) ).slice( 0, 32 ); // Lynbro Forms
			}
			return ( f && ( f.id || f.name ) ) ? String( f.id || f.name ).slice( 0, 64 ) : 'form';
		}
		function field( el ) {
			// Lynbro Forms names its fields lynbro_fields[f1]; the readable name is on the wrapper.
			var named = el.closest && el.closest( '[data-lynbro-name]' );
			if ( named ) {
				return String( named.getAttribute( 'data-lynbro-name' ) ).slice( 0, 64 );
			}
			return String( el.name || el.id || el.type || 'field' ).slice( 0, 64 );
		}
		document.addEventListener( 'focusin', function ( e ) {
			var el = e.target;
			if ( ! el || ! el.form || /^(submit|button|reset|hidden|image)$/.test( el.type || '' ) || 'BUTTON' === el.tagName ) {
				return;
			}
			var key = fid( el ) + '|' + field( el );
			if ( ! started[ fid( el ) ] ) {
				started[ fid( el ) ] = 1;
				goal( 'form_start', fid( el ) );
			}
			if ( ! touched[ key ] ) {
				touched[ key ] = 1;
				push( { t: 'form', fm: fid( el ), fd: field( el ), k: 'focus' } );
			}
		}, { passive: true } );

		// On submit, clear "touched" so they aren't counted as abandoned.
		document.addEventListener( 'submit', function () { touched = {}; }, { passive: true } );

		// On page hide, any still-touched field counts as abandoned.
		window.addEventListener( 'pagehide', function () {
			for ( var key in touched ) {
				if ( touched[ key ] ) {
					var parts = key.split( '|' );
					push( { t: 'form', fm: parts[ 0 ], fd: parts[ 1 ], k: 'abandon' } );
				}
			}
			touched = {}; // The page may come back from the browser's cache.
		}, { capture: true } );
	}

	/* funnel step detection (URL on load, selector on click) */
	function detectFunnel( phase, node ) {
		var F = C.funnels || {};
		for ( var id in F ) {
			var steps = F[ id ];
			for ( var i = 0; i < steps.length; i++ ) {
				var s = steps[ i ];
				if ( s.match === 'url' && phase === 'load' && path.indexOf( s.value ) !== -1 ) {
					push( { t: 'funnel', f: id, st: i } );
				} else if ( s.match === 'event' && phase === 'click' && node && matchesEvent( node, s.value ) ) {
					push( { t: 'funnel', f: id, st: i } );
					if ( consent && sampled ) {
						push( { t: 'step', u: path, l: id + ':' + i, v: i } );
					}
				}
			}
		}
	}

	function matchesEvent( node, value ) {
		try {
			if ( value.charAt( 0 ) === '.' || value.charAt( 0 ) === '#' || value.indexOf( '[' ) !== -1 ) {
				return node.closest && node.closest( value );
			}
			var dv = node.getAttribute && node.getAttribute( 'data-lynbro-event' );
			return dv === value;
		} catch ( e ) {
			return false;
		}
	}

	/* ------------------------------------------------------ active time */

	function bumpActive() {
		if ( visible ) {
			activeMs += Date.now() - lastActive;
		}
		lastActive = Date.now();
	}

	function initVisibility() {
		document.addEventListener( 'visibilitychange', function () {
			bumpActive();
			visible = ( document.visibilityState !== 'hidden' );
			if ( ! visible ) {
				flushEngagement( false );
				send();
			}
		}, { passive: true } );

		window.addEventListener( 'pagehide', function () {
			flushEngagement( true );
			send();
		}, { capture: true } );

		// Back or forward to a page the browser kept in memory: nothing loads again,
		// but the reader is looking at the page again. A page view, not a new visit.
		window.addEventListener( 'pageshow', function ( e ) {
			if ( ! e.persisted ) {
				return;
			}
			clicks = activeMs = sentScroll = sentActive = 0; // maxScroll stays: the page comes back scrolled.
			reported = false;
			lastActive = Date.now();
			visible = ( document.visibilityState !== 'hidden' );
			trackPageview( true );
			send();
		} );

		// Periodic flush.
		setInterval( send, C.flushMs || 10000 );
	}

	/* ------------------------------------------------------ consent gate */

	function resolveConsent() {
		// Respect WP Consent API if present (mirrors the cookie plugin). Until the
		// `statistics` category is granted, only the aggregate layer runs.
		if ( C.journeyEnabled && typeof window.wp_has_consent === 'function' ) {
			try {
				consent = !! window.wp_has_consent( C.consentCategory || 'statistics' );
			} catch ( e ) {
				consent = false;
			}
		} else if ( C.journeyEnabled && ! C.consentApi ) {
			// No CMP installed: be conservative — journey stays off by default.
			consent = false;
		}

		// Decide journey sampling once consent is known.
		sampled = ( ( Math.random() * 100 ) < ( C.sample || 100 ) );

		if ( consent && sampled ) {
			sid = keepSid();
		} else {
			dropSid();
		}

		// React to later consent changes broadcast by WP Consent API.
		document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
			var changed = e.detail || {};
			var cat = C.consentCategory || 'statistics';
			if ( changed[ cat ] === 'allow' && ! consent ) {
				consent = true;
				if ( ! sid && sampled ) {
					sid = keepSid();
				}
			} else if ( changed[ cat ] === 'deny' && consent ) {
				consent = false;
				sid = null;
				dropSid();
			}
		} );
	}

	// The journey token lives in sessionStorage (this tab, until it is closed) so
	// the pages of one visit form one journey. Only ever called with consent.
	function keepSid() {
		var v = null;
		try {
			v = window.sessionStorage.getItem( SID_KEY );
			if ( ! v || ! /^[a-f0-9]{16,64}$/.test( v ) ) {
				v = genSid();
				window.sessionStorage.setItem( SID_KEY, v );
			}
		} catch ( e ) {
			v = v || genSid();
		}
		return v;
	}

	function dropSid() {
		try {
			if ( window.sessionStorage && window.sessionStorage.getItem( SID_KEY ) ) {
				window.sessionStorage.removeItem( SID_KEY );
			}
		} catch ( e ) {}
	}

	function genSid() {
		try {
			var a = new Uint8Array( 16 );
			( window.crypto || window.msCrypto ).getRandomValues( a );
			return Array.prototype.map.call( a, function ( b ) { return ( '0' + b.toString( 16 ) ).slice( -2 ); } ).join( '' );
		} catch ( e ) {
			return String( Date.now() ) + Math.random().toString( 16 ).slice( 2 );
		}
	}

	/* --------------------------------------------------------------- boot */

	/* Automated browser: one beacon so the server counts it as filtered. */
	function sendBot() {
		var url = C.nonce ? C.restUrl + ( C.restUrl.indexOf( '?' ) === -1 ? '?' : '&' ) + '_wpnonce=' + encodeURIComponent( C.nonce ) : C.restUrl;
		var body = JSON.stringify( { wd: 1, events: [ { t: 'pageview', u: path } ] } );
		try {
			if ( navigator.sendBeacon && navigator.sendBeacon( url, new Blob( [ body ], { type: 'application/json' } ) ) ) {
				return;
			}
		} catch ( e ) {}
		try {
			fetch( url, { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json' }, body: body } );
		} catch ( e2 ) {}
	}

	function boot() {
		if ( true === navigator.webdriver ) {
			sendBot();
			return;
		}
		resolveConsent();
		trackPageview();
		detectFunnel( 'load', null );
		initScroll();
		initClicks();
		initSections();
		initForms();
		initVisibility();
		send();
	}

	idle( boot );
} )();
