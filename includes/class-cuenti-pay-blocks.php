<?php
/**
 * Cart/Checkout Blocks integration of «Cuenti Pay» (the script is plain JS, no build step).
 *
 * @package CuentiPay
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Blocks extends AbstractPaymentMethodType {

	protected $name = CUENTI_PAY_GATEWAY_ID;

	public function initialize() {
		$settings       = get_option( 'woocommerce_cuenti_pay_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	public function is_active() {
		$enabled = ! isset( $this->settings['enabled'] ) || 'yes' === $this->settings['enabled'];
		return $enabled && class_exists( 'Cuenti_Pay_Gateway' ) && null === Cuenti_Pay_Gateway::unavailable_reason();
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
		return array(
			'title'       => isset( $this->settings['title'] ) && '' !== $this->settings['title'] ? $this->settings['title'] : __( 'Cuenti Pay', 'cuenti-pay' ),
			'description' => Cuenti_Pay_Description::shown( isset( $this->settings['description'] ) ? $this->settings['description'] : null, Cuenti_Pay_Connection::payment_methods() ), // S26.
			'supports'    => array( 'products' ),
			// H1.4: the method is hidden when the cart total is above this (decimal string, null = no known limit).
			'max_amount'  => class_exists( 'Cuenti_Pay_Gateway' ) ? Cuenti_Pay_Gateway::max_amount_per_link() : null,
		);
	}
}
