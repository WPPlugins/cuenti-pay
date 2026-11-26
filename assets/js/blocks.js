/**
 * «Cuenti Pay» and, since 1.3.6, «Cuenti Pay · Yappy» and «Cuenti Pay · Tarjeta» in the Cart/Checkout Blocks. Plain JS on the WordPress
 * globals (no build step). Each method is registered only when the server sent its data (it is active); the customer is sent to the
 * Cuenti payment link by the server (process_payment redirect).
 */
( function () {
	var wc = window.wc || {};
	var wp = window.wp || {};
	if ( ! wc.wcBlocksRegistry || ! wc.wcSettings || ! wp.element ) {
		return;
	}
	var el = wp.element.createElement;
	var decode = wp.htmlEntities && wp.htmlEntities.decodeEntities ? wp.htmlEntities.decodeEntities : function ( text ) {
		return text;
	};

	[ 'cuenti_pay', 'cuenti_pay_yappy', 'cuenti_pay_card' ].forEach( function ( name ) {
		var data = wc.wcSettings.getSetting( name + '_data', null );
		if ( ! data || ! data.title ) {
			return;
		}
		var title = decode( data.title );
		var description = decode( data.description || '' );

		var Content = function () {
			return el( 'div', { className: 'cuenti-pay-description' }, description );
		};
		var Label = function ( props ) {
			var PaymentMethodLabel = props && props.components && props.components.PaymentMethodLabel;
			return PaymentMethodLabel ? el( PaymentMethodLabel, { text: title } ) : el( 'span', null, title );
		};

		wc.wcBlocksRegistry.registerPaymentMethod( {
			name: name,
			label: el( Label, null ),
			content: el( Content, null ),
			edit: el( Content, null ),
			// Hidden when the cart total is above the connection's per-link limit (the server checks it again).
			canMakePayment: function ( args ) {
				var totals = args && args.cartTotals;
				var max = data.max_amount ? parseFloat( data.max_amount ) : NaN;
				if ( ! totals || isNaN( max ) ) {
					return true;
				}
				var total = parseInt( totals.total_price, 10 ) / Math.pow( 10, totals.currency_minor_unit || 0 );
				return isNaN( total ) || total <= max;
			},
			ariaLabel: title,
			supports: { features: data.supports || [ 'products' ] },
		} );
	} );
} )();
