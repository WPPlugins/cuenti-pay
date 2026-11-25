<?php
/**
 * S26: the checkout description («Descripción» under the payment method) names only the payment methods Cuenti sent in the
 * exchange answer (`payment_methods`, labels as the portal shows them). A description the merchant wrote is never touched.
 * Pure: no WordPress calls (tests/run.php).
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Description {

	/** Default when the methods are unknown (not connected, or an older Cuenti answer). Default applied, owner may change. */
	const NEUTRAL = 'Paga en línea de forma segura con los medios de pago de esta tienda.';

	/** Default of plugin versions before 1.3.0: it named methods a store may not offer (PSE in Panamá). */
	const OLD_DEFAULT = 'Paga con tarjeta, PSE, Nequi o los medios que tu comercio tenga activos en Cuenti Pay.';

	const MAX_METHODS = 20;
	const MAX_LABEL   = 60;

	/**
	 * The labels of the exchange answer's `payment_methods` (`[{code, label}]`): strings only, trimmed, no control characters,
	 * at most 60 characters, de-duplicated, in Cuenti's order. Anything else (field missing, not a list) = no methods.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	public static function parse_methods( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$labels = array();
		foreach ( $value as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['label'] ) || ! is_string( $entry['label'] ) ) {
				continue;
			}
			$label = trim( $entry['label'] );
			if ( '' === $label || preg_match( '/[\x00-\x1F\x7F]/', $label ) || self::length( $label ) > self::MAX_LABEL ) {
				continue;
			}
			if ( ! in_array( $label, $labels, true ) ) {
				$labels[] = $label;
			}
			if ( count( $labels ) >= self::MAX_METHODS ) {
				break;
			}
		}
		return $labels;
	}

	/** «A», «A o B», «A, B o C». */
	public static function join( array $labels ) {
		$labels = array_values( $labels );
		$count  = count( $labels );
		if ( 0 === $count ) {
			return '';
		}
		if ( 1 === $count ) {
			return $labels[0];
		}
		return implode( ', ', array_slice( $labels, 0, $count - 1 ) ) . ' o ' . $labels[ $count - 1 ];
	}

	/** «Paga con Tarjeta, Yappy o Clave.»; the neutral default when there are no labels. */
	public static function for_methods( array $labels ) {
		return 0 === count( $labels ) ? self::NEUTRAL : 'Paga con ' . self::join( $labels ) . '.';
	}

	/**
	 * On connect: the description to store, or null to keep the current one. Replaced only when it is empty, a default (old or
	 * neutral) or the text generated for the previous connection's methods; a customized description is kept.
	 *
	 * @param string|null $current         The stored description (null = never saved).
	 * @param string[]    $labels          Labels of the new connection.
	 * @param string[]    $previous_labels Labels of the connection being replaced (empty when none).
	 * @return string|null
	 */
	public static function on_connect( $current, array $labels, array $previous_labels ) {
		$current = is_string( $current ) ? trim( $current ) : '';
		$target  = self::for_methods( $labels );
		if ( $target === $current ) {
			return null;
		}
		$replaceable = '' === $current
			|| self::OLD_DEFAULT === $current
			|| self::NEUTRAL === $current
			|| ( count( $previous_labels ) > 0 && self::for_methods( $previous_labels ) === $current );
		return $replaceable ? $target : null;
	}

	/**
	 * On disconnect: the neutral default when the description was generated for this connection (or is the old default), else null.
	 *
	 * @param string|null $current
	 * @param string[]    $labels Labels of the connection being closed.
	 * @return string|null
	 */
	public static function on_disconnect( $current, array $labels ) {
		$current   = is_string( $current ) ? trim( $current ) : '';
		$generated = count( $labels ) > 0 && self::for_methods( $labels ) === $current;
		return $generated || self::OLD_DEFAULT === $current ? self::NEUTRAL : null;
	}

	/**
	 * What the customer sees: the old default (stored by versions before 1.3.0) is never shown as is, it becomes the text of the
	 * connection's methods (neutral when unknown) until the store connects again; any other stored text is shown unchanged.
	 *
	 * @param string|null $stored
	 * @param string[]    $labels Labels of the current connection (empty when not connected or unknown).
	 * @return string
	 */
	public static function shown( $stored, array $labels ) {
		if ( ! is_string( $stored ) ) {
			return self::for_methods( $labels );
		}
		return self::OLD_DEFAULT === trim( $stored ) ? self::for_methods( $labels ) : $stored;
	}

	private static function length( $text ) {
		$count = preg_match_all( '/./us', $text );
		return false === $count ? PHP_INT_MAX : $count;
	}

	/**
	 * The gateway settings with the new description. A fresh install has never saved the settings, so `enabled` is missing and
	 * WooCommerce would read it as 'no' (its defaults apply only when the option is not an array): the form default 'yes' is kept.
	 * A merchant's own `enabled` value is never changed.
	 *
	 * @param mixed  $settings    The stored option (anything).
	 * @param string $description The description to store.
	 * @return array
	 */
	public static function with_description( $settings, $description ) {
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$settings['description'] = $description;
		if ( ! isset( $settings['enabled'] ) ) {
			$settings['enabled'] = 'yes';
		}
		return $settings;
	}
}
