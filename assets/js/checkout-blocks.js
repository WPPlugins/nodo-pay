/**
 * Nodo Pay in the WooCommerce block checkout. No build step: uses the globals
 * WooCommerce and WordPress already load (wc.wcBlocksRegistry, wc.wcSettings, wp.element).
 */
( function () {
	'use strict';

	var wc = window.wc || {};
	var wp = window.wp || {};
	if ( ! wc.wcBlocksRegistry || ! wc.wcSettings || ! wp.element ) {
		return;
	}

	var el = wp.element.createElement;
	var decode = ( wp.htmlEntities && wp.htmlEntities.decodeEntities ) || function ( s ) { return s; };
	var settings = wc.wcSettings.getSetting( 'nodo_pay_data', {} );
	var title = decode( settings.title || 'Nodo Pay' );

	// Name on the left, logo alone on the right: the logo never carries text next to it.
	function Label() {
		return el(
			'span',
			{ className: 'nodo-pay-label' },
			el( 'span', { className: 'nodo-pay-label__text' }, title ),
			settings.icon
				? el( 'img', { className: 'nodo-pay-label__logo', src: settings.icon, alt: '', width: 32, height: 32 } )
				: null
		);
	}

	function Content() {
		return el( 'div', { className: 'nodo-pay-desc' }, decode( settings.description || '' ) );
	}

	function canMakePayment( args ) {
		if ( ! settings.available ) {
			return false;
		}
		var totals = args && args.cartTotals;
		if ( totals && totals.total_price ) {
			var minor = parseInt( totals.currency_minor_unit, 10 ) || 0;
			var total = parseInt( totals.total_price, 10 ) / Math.pow( 10, minor );
			if ( total > 0 && ( total < settings.minAmount || total > settings.maxAmount ) ) {
				return false;
			}
		}
		return true;
	}

	wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'nodo_pay',
		label: el( Label ),
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: canMakePayment,
		ariaLabel: title,
		supports: { features: settings.supports || [ 'products' ] }
	} );
} )();
