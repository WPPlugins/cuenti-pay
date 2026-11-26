<?php
/**
 * 1.3.5 (owner 2026-11-26): «Cuenti Pay · Yappy», «Cuenti Pay · Tarjeta» and «Cuenti Pay · Clave» as WooCommerce payment methods of their
 * own, so the ERP lists them and maps each one to its bank; a paid order is moved to the one that paid (Cuenti_Pay_Orders::record_method).
 * 1.3.6 (`woocommerce-separate-methods` S1): «Cuenti Pay · Yappy» and «Cuenti Pay · Tarjeta» are also offered at checkout when the store
 * connection offers YAPPY / CARD; their link offers only that method's channel (Tarjeta = the Wompi channel, with Clave inside). «Cuenti
 * Pay · Clave» is never offered at checkout. No settings of their own: «Activar», the link expiry and the rest are those of «Cuenti Pay».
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
		$this->method_description = null === Cuenti_Pay_Methods::checkout_code( $this->id )
			? sprintf(
				/* translators: %s: payment method (Clave). */
				__( 'Cuenti Pay pone este medio en los pedidos pagados con %s, para que tu sistema contable los envíe a su banco. No aparece en el pago de la tienda: se paga dentro de «Cuenti Pay · Tarjeta».', 'cuenti-pay' ),
				$method['label']
			)
			: sprintf(
				/* translators: %s: payment method (Yappy, Tarjeta). */
				__( 'Aparece en el pago de la tienda cuando tu conexión de Cuenti Pay tiene %s, y Cuenti Pay pone este medio en los pedidos pagados con él, para que tu sistema contable los envíe a su banco. Se activa y se configura en Cuenti Pay.', 'cuenti-pay' ),
				$method['label']
			);
		$this->description = (string) Cuenti_Pay_Methods::checkout_description( $this->id, Cuenti_Pay_Methods::codes_of( Cuenti_Pay_Connection::get() ) );
		$this->supports    = array( 'products' );
		$this->form_fields = array();
		$this->enabled     = 'yes';
	}

	/**
	 * No saved settings: always «on», so the WooCommerce Payments screen and `/wc/v3/payment_gateways` agree (the parent would recompute
	 * `enabled` from an option that never exists and show it off). Whether it is offered at checkout is is_available().
	 */
	public function init_settings() {
		$this->settings = array( 'enabled' => 'yes' );
		$this->enabled  = 'yes';
	}

	/**
	 * 1.3.6: Yappy / Tarjeta when «Cuenti Pay» is on, connected in the store currency, the connection offers the method and the total fits
	 * the per-link limit (the same rules as «Cuenti Pay»). Clave: never.
	 */
	public function is_available() {
		if ( null === Cuenti_Pay_Methods::checkout_code( $this->id ) || ! Cuenti_Pay_Gateway::separate_offered( $this->id ) ) {
			return false;
		}
		return Cuenti_Pay_Payload::within_limit( $this->get_order_total(), Cuenti_Pay_Gateway::max_amount_per_link() );
	}

	/** The same order flow as «Cuenti Pay», with the link limited to this method (S2). */
	public function process_payment( $order_id ) {
		$code = Cuenti_Pay_Methods::checkout_code( $this->id );
		if ( null === $code || ! Cuenti_Pay_Gateway::separate_offered( $this->id ) ) {
			wc_add_notice( __( 'No pudimos crear el link de pago. Intenta de nuevo en un momento.', 'cuenti-pay' ), 'error' );
			return array( 'result' => 'failure' );
		}
		return Cuenti_Pay_Gateway::pay( $order_id, $code );
	}

	/** Nothing to save. */
	public function process_admin_options() {
		return true;
	}

	/** No settings of its own: a pointer to «Cuenti Pay». */
	public function admin_options() {
		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo wp_kses_post( wpautop( $this->get_method_description() ) );
		echo '<p><a href="' . esc_url( Cuenti_Pay_Connect::settings_url() ) . '">' . esc_html__( 'Ir a los ajustes de Cuenti Pay', 'cuenti-pay' ) . '</a></p>';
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
