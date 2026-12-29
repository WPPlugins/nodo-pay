/**
 * Order page: while the charge is open, asks the store every few seconds
 * whether the payment arrived, and reloads the page when the state changes.
 */
( function () {
	'use strict';

	var box = document.querySelector( '.nodo-pay-box[data-state="open"]' );
	var cfg = window.nodoPayStatus || {};
	if ( ! box || ! window.fetch || ! cfg.ajaxUrl ) {
		return;
	}

	var every = cfg.every || 10000;
	var maxMs = cfg.maxMs || 45 * 60 * 1000;
	var started = Date.now();

	function tick() {
		if ( Date.now() - started > maxMs ) {
			return;
		}
		var body = new URLSearchParams();
		body.append( 'action', 'nodo_pay_status' );
		body.append( 'order_id', box.getAttribute( 'data-order' ) );
		body.append( 'key', box.getAttribute( 'data-key' ) );

		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success && res.data && res.data.state && res.data.state !== 'open' ) {
					window.location.reload();
					return;
				}
				setTimeout( tick, every );
			} )
			.catch( function () {
				setTimeout( tick, every * 2 );
			} );
	}

	setTimeout( tick, every );
} )();
