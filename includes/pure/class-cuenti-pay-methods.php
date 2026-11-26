<?php
/**
 * 1.3.5 (owner 2026-11-26): the payment methods the order can end with. The checkout shows ONE method («Cuenti Pay»); the ERP maps every
 * WooCommerce payment method to its bank, so the methods that can pay a link also exist as their own WooCommerce payment methods (never
 * offered at checkout) and a paid order moves to the one that paid it. Pure: no WordPress calls.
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
