<?php
/**
 * The payment method «Cuenti Pay»: settings (one connect button + collapsed advanced options), availability,
 * process_payment and the admin notice. Design §4.3. Refunds are out of scope (made outside Cuenti).
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cuenti_Pay_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = CUENTI_PAY_GATEWAY_ID;
		$this->has_fields         = false;
		$this->method_title       = __( 'Cuenti Pay', 'cuenti-pay' );
		$this->method_description = __( 'Cobra el carrito con un link de pago de Cuenti Pay. Los reembolsos se hacen fuera de Cuenti.', 'cuenti-pay' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title' );
		// S26: never the 1.2.x default that named PSE / Nequi; the connection's own methods instead (Cuenti_Pay_Description::shown).
		$this->description = Cuenti_Pay_Description::shown( isset( $this->settings['description'] ) ? $this->settings['description'] : null, Cuenti_Pay_Connection::payment_methods() );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Activar', 'cuenti-pay' ),
				'type'    => 'checkbox',
				'label'   => __( 'Ofrecer Cuenti Pay en el pago', 'cuenti-pay' ),
				'default' => 'yes',
			),
			'title'          => array(
				'title'       => __( 'Título', 'cuenti-pay' ),
				'type'        => 'text',
				'description' => __( 'Lo que ve el cliente al elegir cómo pagar.', 'cuenti-pay' ),
				'default'     => __( 'Cuenti Pay', 'cuenti-pay' ),
				'desc_tip'    => true,
			),
			'description'    => array(
				'title'       => __( 'Descripción', 'cuenti-pay' ),
				'type'        => 'textarea',
				'description' => __( 'El texto que ve el cliente debajo del título.', 'cuenti-pay' ),
				'default'     => __( 'Paga en línea de forma segura con los medios de pago de esta tienda.', 'cuenti-pay' ),
				'desc_tip'    => true,
			),
			'expiry_minutes' => array(
				'title'             => __( 'Vencimiento del link (minutos)', 'cuenti-pay' ),
				'type'              => 'number',
				'description'       => __( 'Entre 60 y 1440 minutos. Si el link vence sin pago, el pedido se cancela.', 'cuenti-pay' ),
				'default'           => '60',
				'custom_attributes' => array(
					'min'  => (string) Cuenti_Pay_Payload::EXPIRY_MIN,
					'max'  => (string) Cuenti_Pay_Payload::EXPIRY_MAX,
					'step' => '1',
				),
			),
			'show_all'       => array(
				'title'       => __( 'Cuenti Pay con todos los medios', 'cuenti-pay' ),
				'type'        => 'checkbox',
				'label'       => __( 'Mostrar también Cuenti Pay con todos los medios', 'cuenti-pay' ),
				'description' => __( 'Si tu conexión tiene Yappy o tarjeta, el pago muestra «Cuenti Pay · Yappy» y «Cuenti Pay · Tarjeta» por separado y oculta «Cuenti Pay». Activa esta opción para mostrarlo también.', 'cuenti-pay' ),
				'default'     => 'no',
			),
			'debug'          => array(
				'title'       => __( 'Registro de depuración', 'cuenti-pay' ),
				'type'        => 'checkbox',
				'label'       => __( 'Guardar el registro en WooCommerce > Estado > Registros (fuente cuenti-pay)', 'cuenti-pay' ),
				'description' => __( 'Solo guarda números de pedido, de link y códigos de error. Nunca claves.', 'cuenti-pay' ),
				'default'     => 'no',
			),
		);
	}

	/** Keeps the expiry inside 60..1440. */
	public function validate_expiry_minutes_field( $key, $value ) {
		return (string) Cuenti_Pay_Payload::expiry_minutes( $value );
	}

	/**
	 * Connected, the store currency is the connected one (COP or USD), and the total fits the per-link limit (H1.4). 1.3.6 (S3): hidden
	 * when a separate method («Cuenti Pay · Yappy» / «· Tarjeta») is offered, unless «Mostrar también Cuenti Pay con todos los medios».
	 */
	public function is_available() {
		if ( ! parent::is_available() || null !== self::unavailable_reason() ) {
			return false;
		}
		if ( ! Cuenti_Pay_Methods::show_general( Cuenti_Pay_Methods::codes_of( Cuenti_Pay_Connection::get() ), $this->get_option( 'show_all', 'no' ) ) ) {
			return false;
		}
		return Cuenti_Pay_Payload::within_limit( $this->get_order_total(), self::max_amount_per_link() );
	}

	/** The saved settings of «Cuenti Pay» (an empty array before the first save). */
	public static function main_settings() {
		$settings = get_option( 'woocommerce_' . CUENTI_PAY_GATEWAY_ID . '_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/** «Activar» of «Cuenti Pay» (default yes): it also turns the separate methods on and off. */
	public static function main_enabled() {
		$settings = self::main_settings();
		return ! isset( $settings['enabled'] ) || 'yes' === $settings['enabled'];
	}

	/**
	 * 1.3.6 (S1): whether a separate checkout method (`cuenti_pay_yappy`, `cuenti_pay_card`) can be offered, cart total aside: «Cuenti
	 * Pay» is on, connected in the store currency, and the connection offers that method.
	 */
	public static function separate_offered( $id ) {
		return self::main_enabled() && null === self::unavailable_reason()
			&& in_array( $id, Cuenti_Pay_Methods::separate_ids( Cuenti_Pay_Methods::codes_of( Cuenti_Pay_Connection::get() ) ), true );
	}

	/** 1.3.6 (S3): whether the general «Cuenti Pay» can be offered, cart total aside (the blocks integration). */
	public static function general_offered() {
		$settings = self::main_settings();
		return self::main_enabled() && null === self::unavailable_reason()
			&& Cuenti_Pay_Methods::show_general( Cuenti_Pay_Methods::codes_of( Cuenti_Pay_Connection::get() ), isset( $settings['show_all'] ) ? $settings['show_all'] : 'no' );
	}

	/** The connection's `limits.max_amount_per_link` (decimal string) or null when unknown. */
	public static function max_amount_per_link() {
		$connection = Cuenti_Pay_Connection::get();
		return null !== $connection && isset( $connection['limits']['max_amount_per_link'] ) && is_string( $connection['limits']['max_amount_per_link'] )
			? $connection['limits']['max_amount_per_link']
			: null;
	}

	/**
	 * Why the method is not offered, or null when it can be offered.
	 *
	 * @return string|null 'not_connected' | 'currency'
	 */
	public static function unavailable_reason() {
		$currency = Cuenti_Pay_Connection::currency();
		if ( null === $currency ) {
			return 'not_connected';
		}
		return get_woocommerce_currency() === $currency ? null : 'currency';
	}

	public function process_payment( $order_id ) {
		return self::pay( $order_id, null );
	}

	/**
	 * The checkout payment of every Cuenti Pay method: creates (or reuses) the order's link and sends the customer to it. 1.3.6: a separate
	 * method passes its code (YAPPY / CARD) so the link offers only the channels with it (S2); null = every method of the connection.
	 *
	 * @param int         $order_id
	 * @param string|null $method
	 * @return array
	 */
	public static function pay( $order_id, $method ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || null !== self::unavailable_reason() || $order->get_currency() !== Cuenti_Pay_Connection::currency() ) {
			wc_add_notice( __( 'No pudimos crear el link de pago. Intenta de nuevo en un momento.', 'cuenti-pay' ), 'error' );
			return array( 'result' => 'failure' );
		}
		$settings = self::main_settings();
		$result   = Cuenti_Pay_Orders::start_payment( $order, isset( $settings['expiry_minutes'] ) ? $settings['expiry_minutes'] : '60', $method );
		if ( empty( $result['ok'] ) ) {
			wc_add_notice( __( 'No pudimos crear el link de pago. Intenta de nuevo en un momento.', 'cuenti-pay' ), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( ! empty( $result['settled'] ) ) {
			// A previous link of this order was already paid: no new link, straight to the order-received page.
			return array(
				'result'   => 'success',
				'redirect' => $result['url'],
			);
		}
		if ( ! $order->has_status( 'pending' ) ) {
			$order->update_status( 'pending' );
		}
		// The cart is emptied by WooCommerce on the order-received page; a customer who leaves the link keeps it.
		return array(
			'result'   => 'success',
			'redirect' => $result['url'],
		);
	}

	/** Settings page: the connection box first, the usual fields collapsed under «Opciones avanzadas». */
	public function admin_options() {
		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo wp_kses_post( wpautop( $this->get_method_description() ) );
		Cuenti_Pay_Connect::render_box();
		echo '<details class="cuenti-pay-advanced" style="margin-top:24px"><summary style="cursor:pointer;font-weight:600">'
			. esc_html__( 'Opciones avanzadas', 'cuenti-pay' ) . '</summary>';
		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table></details>';
	}
}
