/**
 * Lynbro Analytics — "Don't count this browser" switch on the Settings screen.
 *
 * Sets or removes the first-party localStorage flag lynbro_analytics_ignore on
 * this site's address, only when the site owner presses the button. The
 * front-end tracker reads it and sends nothing from this browser.
 */
( function () {
	'use strict';

	var box = document.querySelector( '.lan-optout' );
	if ( ! box ) {
		return;
	}
	var key = box.getAttribute( 'data-key' );
	var state = box.querySelector( '.lan-optout-state' );
	var btn = box.querySelector( '.lan-optout-btn' );
	var store;
	try {
		store = window.localStorage;
		store.getItem( key );
	} catch ( e ) {
		return; // Storage blocked: keep the switch hidden.
	}

	function render() {
		var on = '1' === store.getItem( key );
		state.textContent = state.getAttribute( on ? 'data-on' : 'data-off' );
		btn.textContent = btn.getAttribute( on ? 'data-on' : 'data-off' );
	}

	btn.addEventListener( 'click', function () {
		if ( '1' === store.getItem( key ) ) {
			store.removeItem( key );
		} else {
			store.setItem( key, '1' );
		}
		render();
	} );

	box.hidden = false;
	render();
}() );
