/**
 * LookupTax VAT Check: shows "Registered to: <name>" in the Checkout block
 * order summary. The name comes from the Store API cart extension data
 * (extensions['lookuptax-vat-check'].registered_name) and is rendered as a
 * React text node, so it is escaped. No build step; no remote assets.
 */
( function ( wp, wc ) {
	'use strict';
	if ( ! wp || ! wp.element || ! wp.plugins || ! wc || ! wc.blocksCheckout || ! wc.blocksCheckout.ExperimentalOrderMeta ) {
		return;
	}
	var el = wp.element.createElement;
	var OrderMeta = wc.blocksCheckout.ExperimentalOrderMeta;
	var data = wc.wcSettings && wc.wcSettings.getSetting ? wc.wcSettings.getSetting( 'lookuptax-vat-check_data', {} ) : {};
	var template = data && typeof data.registeredTo === 'string' && data.registeredTo.indexOf( '%s' ) !== -1 ? data.registeredTo : 'Registered to: %s';

	function RegisteredName( props ) {
		var ext = props && props.extensions ? props.extensions[ 'lookuptax-vat-check' ] : null;
		var name = ext && typeof ext.registered_name === 'string' ? ext.registered_name : '';
		if ( ! name ) {
			return null;
		}
		return el(
			'div',
			{ className: 'wc-block-components-totals-wrapper lookuptax-vat-name' },
			el( 'div', { className: 'wc-block-components-totals-item' }, template.split( '%s' ).join( name ) )
		);
	}

	wp.plugins.registerPlugin( 'lookuptax-vat-check', {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( OrderMeta, null, el( RegisteredName, null ) );
		},
	} );
} )( window.wp, window.wc );
