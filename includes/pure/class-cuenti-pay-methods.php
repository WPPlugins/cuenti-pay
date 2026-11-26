<?php
/**
 * 1.3.5 (owner 2026-11-26): the payment methods the order can end with. The ERP maps every WooCommerce payment method to its bank, so the
 * methods that can pay a link also exist as their own WooCommerce payment methods and a paid order moves to the one that paid it.
 * 1.3.6 (`woocommerce-separate-methods`): Yappy and Tarjeta are also offered at checkout when the connection offers them (CHECKOUT_CODES);
 * the general «Cuenti Pay» is hidden then unless the merchant shows it again. Pure: no WordPress calls.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Methods {

	/** The method shown at checkout (and kept by an order whose method is unknown or not listed below). */
	const CHECKOUT_ID = 'cuenti_pay';

	/** Method code of Cuenti (`paid.method`) => its own WooCommerce payment method id and Spanish name. */
	const OWN = array(
		'YAPPY' => array( 'id' => 'cuenti_pay_yappy', 'label' => 'Yappy' ),
		'CARD'  => array( 'id' => 'cuenti_pay_card', 'label' => 'Tarjeta' ),
		'CLAVE' => array( 'id' => 'cuenti_pay_clave', 'label' => 'Clave' ),
	);

	const TITLE_PREFIX = 'Cuenti Pay · ';

	/**
	 * 1.3.6 (`woocommerce-separate-methods` S1): the methods offered at checkout as their own entry, in checkout order. Clave is not one:
	 * it is offered inside the same channel as the card (Wompi Panamá), so «Cuenti Pay · Tarjeta» opens both.
	 */
	const CHECKOUT_CODES = array( 'YAPPY', 'CARD' );

	/**
	 * A connection saved before 1.3.6 kept only the labels of its methods: these known labels (as Cuenti sends them) give back their
	 * codes. Any other label gives nothing; the store gets the codes when it connects again.
	 */
	const LEGACY_LABELS = array(
		'Yappy'   => 'YAPPY',
		'Tarjeta' => 'CARD',
		'Clave'   => 'CLAVE',
	);

	const MAX_CODES = 20;

	/** Every id of this plugin, the checkout one first. */
	public static function all_ids() {
		$ids = array( self::CHECKOUT_ID );
		foreach ( self::OWN as $method ) {
			$ids[] = $method['id'];
		}
		return $ids;
	}

	/** True for an order paid or being paid through this plugin (any of its ids). */
	public static function is_cuenti_pay( $payment_method ) {
		return is_string( $payment_method ) && in_array( $payment_method, self::all_ids(), true );
	}

	/** The own payment method id of a Cuenti method code, or null (the order keeps `cuenti_pay`). */
	public static function gateway_for( $code ) {
		return is_string( $code ) && isset( self::OWN[ $code ] ) ? self::OWN[ $code ]['id'] : null;
	}

	/** «Cuenti Pay · Yappy» for an own id; null for the checkout id (its title is configurable) or an unknown id. */
	public static function title_of( $id ) {
		foreach ( self::OWN as $method ) {
			if ( $method['id'] === $id ) {
				return self::TITLE_PREFIX . $method['label'];
			}
		}
		return null;
	}

	/**
	 * The codes of the exchange answer's `payment_methods` (`[{code, label}]`): valid codes only (`^[A-Z0-9_]{2,32}$`, the API's own
	 * rule), de-duplicated, in Cuenti's order. Anything else = no codes.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	public static function parse_codes( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$codes = array();
		foreach ( $value as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['code'] ) || ! is_string( $entry['code'] ) || ! preg_match( '/^[A-Z0-9_]{2,32}$/', $entry['code'] ) ) {
				continue;
			}
			if ( ! in_array( $entry['code'], $codes, true ) ) {
				$codes[] = $entry['code'];
			}
			if ( count( $codes ) >= self::MAX_CODES ) {
				break;
			}
		}
		return $codes;
	}

	/**
	 * The method codes of a stored connection: its `method_codes` (1.3.6+), else derived from its labels (LEGACY_LABELS). Not connected
	 * or nothing known = none.
	 *
	 * @param array|null $connection
	 * @return string[]
	 */
	public static function codes_of( $connection ) {
		if ( ! is_array( $connection ) ) {
			return array();
		}
		if ( isset( $connection['method_codes'] ) && is_array( $connection['method_codes'] ) ) {
			return array_values( array_filter( $connection['method_codes'], 'is_string' ) );
		}
		$codes = array();
		$labels = isset( $connection['payment_methods'] ) && is_array( $connection['payment_methods'] ) ? $connection['payment_methods'] : array();
		foreach ( $labels as $label ) {
			if ( is_string( $label ) && isset( self::LEGACY_LABELS[ $label ] ) && ! in_array( self::LEGACY_LABELS[ $label ], $codes, true ) ) {
				$codes[] = self::LEGACY_LABELS[ $label ];
			}
		}
		return $codes;
	}

	/**
	 * The separate checkout methods (ids) a connection with these codes offers, in checkout order.
	 *
	 * @param string[] $codes
	 * @return string[]
	 */
	public static function separate_ids( array $codes ) {
		$ids = array();
		foreach ( self::CHECKOUT_CODES as $code ) {
			if ( in_array( $code, $codes, true ) ) {
				$ids[] = self::OWN[ $code ]['id'];
			}
		}
		return $ids;
	}

	/** The `method` a separate checkout method sends with the link (YAPPY / CARD), or null (general method, Clave, unknown id). */
	public static function checkout_code( $id ) {
		foreach ( self::CHECKOUT_CODES as $code ) {
			if ( self::OWN[ $code ]['id'] === $id ) {
				return $code;
			}
		}
		return null;
	}

	/**
	 * What the customer reads under a separate checkout method: «Paga con Yappy.», «Paga con Tarjeta o Clave.» (Clave when the connection
	 * offers it: it is paid inside the card channel). Null for any other id.
	 *
	 * @param string   $id
	 * @param string[] $codes The connection's method codes.
	 * @return string|null
	 */
	public static function checkout_description( $id, array $codes ) {
		$code = self::checkout_code( $id );
		if ( null === $code ) {
			return null;
		}
		$labels = array( self::OWN[ $code ]['label'] );
		if ( 'CARD' === $code && in_array( 'CLAVE', $codes, true ) ) {
			$labels[] = self::OWN['CLAVE']['label'];
		}
		return Cuenti_Pay_Description::for_methods( $labels );
	}

	/**
	 * S3: the general «Cuenti Pay» (every method) is offered when no separate method is, or when the merchant turned on «Mostrar también
	 * Cuenti Pay con todos los medios» (`show_all` = 'yes'; default no).
	 *
	 * @param string[]    $codes    The connection's method codes.
	 * @param string|null $show_all The setting value.
	 */
	public static function show_general( array $codes, $show_all ) {
		return 'yes' === $show_all || 0 === count( self::separate_ids( $codes ) );
	}

	/**
	 * What a paid order becomes from the method that paid it (`Cuenti_Pay_Status::paid_method`): an own method = its id and its fixed title
	 * (the same text the ERP sees in the method list); another method = no id change and «Cuenti Pay · <label or code>»; nothing known =
	 * nothing changes.
	 *
	 * @param array $method array{code: string|null, label: string|null}.
	 * @return array{id: string|null, title: string|null}
	 */
	public static function for_paid( array $method ) {
		$code = isset( $method['code'] ) ? $method['code'] : null;
		$id   = self::gateway_for( $code );
		if ( null !== $id ) {
			return array( 'id' => $id, 'title' => self::title_of( $id ) );
		}
		$name = isset( $method['label'] ) && is_string( $method['label'] ) && '' !== $method['label']
			? $method['label']
			: ( is_string( $code ) && '' !== $code ? $code : null );
		return array( 'id' => null, 'title' => null === $name ? null : self::TITLE_PREFIX . $name );
	}
}
