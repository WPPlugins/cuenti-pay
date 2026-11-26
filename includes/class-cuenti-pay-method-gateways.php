<?php
/**
 * 1.3.5 (owner 2026-11-26): «Cuenti Pay · Yappy», «Cuenti Pay · Tarjeta» and «Cuenti Pay · Clave» as WooCommerce payment methods of their
 * own, so the ERP lists them and maps each one to its bank. They are NEVER offered at checkout (the customer picks the method inside the
 * Cuenti Pay link); only a paid order is moved to them (Cuenti_Pay_Orders::record_method). No settings, no payment processing.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Cuenti_Pay_Record_Gateway extends WC_Payment_Gateway {

	/** The Cuenti method code of this payment method (a key of Cuenti_Pay_Methods::OWN). */
	const CODE = '';

	public function __construct() {
		$method                   = Cuenti_Pay_Methods::OWN[ static::CODE ];
		$this->id                 = $method['id'];
		$this->has_fields         = false;
		$this->title              = Cuenti_Pay_Methods::title_of( $this->id );
		$this->method_title       = $this->title;
		$this->method_description = sprintf(
			/* translators: %s: payment method (Yappy, Tarjeta, Clave). */
			__( 'Cuenti Pay pone este medio en los pedidos pagados con %s, para que tu sistema contable los envíe a su banco. No aparece en el pago de la tienda: el cliente elige el medio dentro del link de Cuenti Pay.', 'cuenti-pay' ),
			$method['label']
		);
		$this->supports    = array( 'products' );
		$this->form_fields = array();
		$this->enabled     = 'yes';
	}

	/**
	 * No saved settings: always «on», so the WooCommerce Payments screen and `/wc/v3/payment_gateways` agree (the parent would recompute
	 * `enabled` from an option that never exists and show it off). It is still never offered at checkout (is_available).
	 */
	public function init_settings() {
		$this->settings = array( 'enabled' => 'yes' );
		$this->enabled  = 'yes';
	}

	/** Never offered at checkout. */
	public function is_available() {
		return false;
	}

	/** Nothing to save. */
	public function process_admin_options() {
		return true;
	}
}

final class Cuenti_Pay_Gateway_Yappy extends Cuenti_Pay_Record_Gateway {
	const CODE = 'YAPPY';
}

final class Cuenti_Pay_Gateway_Card extends Cuenti_Pay_Record_Gateway {
	const CODE = 'CARD';
}

final class Cuenti_Pay_Gateway_Clave extends Cuenti_Pay_Record_Gateway {
	const CODE = 'CLAVE';
}
