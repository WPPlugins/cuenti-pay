<?php
/**
 * Cart/Checkout Blocks integration of «Cuenti Pay» and, since 1.3.6 (`woocommerce-separate-methods` S5), of «Cuenti Pay · Yappy» and
 * «Cuenti Pay · Tarjeta»: one instance per payment method, active exactly when the classic checkout would offer it (cart total aside:
 * the script hides a method above the per-link limit). The script is plain JS, no build step.
 *
 * @package CuentiPay
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Blocks extends AbstractPaymentMethodType {

	/** @param string $id A payment method id of this plugin offered at checkout (`cuenti_pay`, `cuenti_pay_yappy`, `cuenti_pay_card`). */
	public function __construct( $id = CUENTI_PAY_GATEWAY_ID ) {
		$this->name = $id;
	}

	/** The general «Cuenti Pay» first, then the separate methods (Cuenti_Pay_Methods::CHECKOUT_CODES). */
	public static function ids() {
		$ids = array( CUENTI_PAY_GATEWAY_ID );
		foreach ( Cuenti_Pay_Methods::CHECKOUT_CODES as $code ) {
			$ids[] = Cuenti_Pay_Methods::OWN[ $code ]['id'];
		}
		return $ids;
	}

	public function initialize() {
		$this->settings = Cuenti_Pay_Gateway::main_settings();
	}

	public function is_active() {
		return CUENTI_PAY_GATEWAY_ID === $this->name ? Cuenti_Pay_Gateway::general_offered() : Cuenti_Pay_Gateway::separate_offered( $this->name );
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'cuenti-pay-blocks',
			CUENTI_PAY_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			CUENTI_PAY_VERSION,
			true
		);
		return array( 'cuenti-pay-blocks' );
	}

	public function get_payment_method_data() {
		$general = CUENTI_PAY_GATEWAY_ID === $this->name;
		return array(
			'name'        => $this->name,
			'title'       => $general
				? ( isset( $this->settings['title'] ) && '' !== $this->settings['title'] ? $this->settings['title'] : __( 'Cuenti Pay', 'cuenti-pay' ) )
				: Cuenti_Pay_Methods::title_of( $this->name ),
			'description' => $general
				? Cuenti_Pay_Description::shown( isset( $this->settings['description'] ) ? $this->settings['description'] : null, Cuenti_Pay_Connection::payment_methods() ) // S26.
				: (string) Cuenti_Pay_Methods::checkout_description( $this->name, Cuenti_Pay_Methods::codes_of( Cuenti_Pay_Connection::get() ) ),
			'supports'    => array( 'products' ),
			// H1.4: the method is hidden when the cart total is above this (decimal string, null = no known limit).
			'max_amount'  => Cuenti_Pay_Gateway::max_amount_per_link(),
		);
	}
}
