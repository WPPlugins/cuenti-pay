<?php
/**
 * Payment link body from plain order data (pure: no WordPress calls).
 *
 * Contract: `POST <api_base>/store/checkout-links` (design §6.2): currency, channels and branch come from the connection.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Payload {

	const CONCEPT_MAX        = 100;
	const NAME_MAX           = 100;
	const EMAIL_MAX          = 254;
	const RETURN_URL_MAX     = 500;
	const IDEMPOTENCY_MAX    = 128;
	const EXPIRY_DEFAULT     = 60;
	const EXPIRY_MIN         = 60; // The API refuses links that live less than 60 minutes.
	const EXPIRY_MAX         = 1440;
	const SUPPORTED_CURRENCY = array( 'COP', 'USD' );

	/** Dialling codes of the billing countries the plugin knows (ISO 3166-1 alpha-2). */
	const DIAL_CODES = array(
		'CO' => '57',
		'PA' => '507',
		'EC' => '593',
		'PE' => '51',
		'VE' => '58',
		'MX' => '52',
		'CL' => '56',
		'AR' => '54',
		'CR' => '506',
		'ES' => '34',
		'US' => '1',
	);

	/** Common top-level domains (same list as the API's anti-phishing rule for a concept). */
	const COMMON_TLDS = 'com|net|org|co|pa|io|ly|me|info|biz|xyz|app|site|online|shop|store|link|club|top|live|page|dev|ai|cc|tv|ws|to|gl|us|es|mx|ar|cl|pe|ec|ve|br|uk|eu|de|fr|gov|edu|tk|ml|ga|cf|gq';

	/**
	 * Order total as a plain decimal string with at most 2 decimals ("125000", "19.99", "19.90"); null when not a positive amount.
	 *
	 * @param mixed $total float, int or numeric string.
	 * @return string|null
	 */
	public static function amount( $total ) {
		if ( is_int( $total ) ) {
			$total = (string) $total;
		} elseif ( is_float( $total ) ) {
			if ( ! is_finite( $total ) ) {
				return null;
			}
			$total = sprintf( '%.2f', round( $total, 2 ) );
		}
		if ( ! is_string( $total ) ) {
			return null;
		}
		$minor = self::rounded_minor( trim( $total ) );
		if ( null === $minor || $minor <= 0 ) {
			return null;
		}
		$units = intdiv( $minor, 100 );
		$cents = $minor % 100;
		return 0 === $cents ? (string) $units : sprintf( '%d.%02d', $units, $cents );
	}

	/**
	 * Exact minor units (cents) of a decimal string with at most 2 decimals; null otherwise. Used to compare amounts.
	 *
	 * @param mixed $amount
	 * @return int|null
	 */
	public static function minor_units( $amount ) {
		if ( ! is_string( $amount ) || ! preg_match( '/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/', $amount, $m ) ) {
			return null;
		}
		$cents = isset( $m[2] ) ? str_pad( $m[2], 2, '0' ) : '00';
		return ( (int) $m[1] ) * 100 + (int) $cents;
	}

	/** False only when both are readable and the total is above the per-link limit (H1.4: hide the method). */
	public static function within_limit( $total, $limit ) {
		$amount = self::amount( $total );
		$total  = null === $amount ? null : self::minor_units( $amount );
		$limit  = self::minor_units( is_string( $limit ) ? $limit : null );
		return null === $total || null === $limit || $total <= $limit;
	}

	/** Cents of a non-negative decimal string, rounded half up to 2 decimals; null when not a plain decimal. */
	private static function rounded_minor( $text ) {
		if ( ! preg_match( '/^([0-9]+)(?:\.([0-9]+))?$/', $text, $m ) ) {
			return null;
		}
		$units = ltrim( $m[1], '0' );
		if ( strlen( $units ) > 13 ) {
			return null;
		}
		$fraction = isset( $m[2] ) ? $m[2] : '';
		$cents    = (int) substr( str_pad( $fraction, 2, '0' ), 0, 2 );
		$minor    = ( (int) $units ) * 100 + $cents;
		if ( strlen( $fraction ) > 2 && (int) $fraction[2] >= 5 ) {
			++$minor;
		}
		return $minor;
	}

	/**
	 * «Pedido #<n> – <tienda>», cleaned and cut to 100 characters. The store name is left out when it looks like a web address
	 * (the API refuses such a concept) or when `$with_store` is false.
	 */
	public static function concept( $order_number, $store_name, $with_store = true ) {
		$concept = 'Pedido #' . self::clean_text( (string) $order_number );
		$store   = self::clean_text( (string) $store_name );
		if ( $with_store && '' !== $store && ! self::looks_like_web_address( $store ) ) {
			$concept .= " \u{2013} " . $store;
		}
		return self::cut( $concept, self::CONCEPT_MAX );
	}

	/** Same rule as the API's `looksLikeWebAddress`. */
	public static function looks_like_web_address( $text ) {
		$patterns = array(
			'/https?:/i',
			'~://~',
			'/(?:^|[^\p{L}\p{N}])www\./iu',
			'/(?:^|[^\p{L}\p{N}.@-])[\p{L}\p{N}-]+\.(?:' . self::COMMON_TLDS . ')(?![\p{L}\p{N}])/iu',
			'/(?:^|[^\p{L}\p{N}.@-])[\p{L}\p{N}-]{2,}(?:\.[\p{L}\p{N}-]{2,})+\.\p{L}{2,}(?![\p{L}\p{N}])/iu',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Phone as the API wants it: national digits (7..15) and `+<dialling code>` when the billing country is known.
	 * Empty array = leave the phone out.
	 *
	 * @return array{phone?: string, phone_prefix?: string}
	 */
	public static function phone( $raw, $country ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}
		$raw     = trim( $raw );
		$country = strtoupper( trim( (string) $country ) );
		$code    = isset( self::DIAL_CODES[ $country ] ) ? self::DIAL_CODES[ $country ] : null;
		$digits  = preg_replace( '/[^0-9]+/', '', $raw );
		$intl    = '+' === $raw[0] || 0 === strpos( $raw, '00' );
		if ( 0 === strpos( $raw, '00' ) ) {
			$digits = substr( $digits, 2 );
		}
		if ( $intl ) {
			// An international number is kept only when it carries the billing country's code (it cannot be split otherwise).
			if ( null === $code || 0 !== strpos( $digits, $code ) ) {
				return array();
			}
			$digits = substr( $digits, strlen( $code ) );
		} elseif ( 'CO' === $country && 12 === strlen( $digits ) && 0 === strpos( $digits, '57' ) ) {
			$digits = substr( $digits, 2 );
		} elseif ( 'PA' === $country && 11 === strlen( $digits ) && 0 === strpos( $digits, '507' ) ) {
			$digits = substr( $digits, 3 );
		}
		if ( strlen( $digits ) < 7 || strlen( $digits ) > 15 ) {
			return array();
		}
		$out = array( 'phone' => $digits );
		if ( null !== $code ) {
			$out['phone_prefix'] = '+' . $code;
		}
		return $out;
	}

	/**
	 * Payer block from billing data (`first_name`, `last_name`, `email`, `phone`, `country`); empty or invalid fields omitted.
	 *
	 * @param array $billing
	 * @return array
	 */
	public static function payer( array $billing ) {
		$get   = function ( $key ) use ( $billing ) {
			return isset( $billing[ $key ] ) && is_scalar( $billing[ $key ] ) ? (string) $billing[ $key ] : '';
		};
		$payer = array();
		$name  = self::cut( self::clean_text( $get( 'first_name' ) . ' ' . $get( 'last_name' ) ), self::NAME_MAX );
		if ( '' !== $name ) {
			$payer['full_name'] = $name;
		}
		$email = trim( $get( 'email' ) );
		if ( '' !== $email && strlen( $email ) <= self::EMAIL_MAX && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			$payer['email'] = $email;
		}
		return array_merge( $payer, self::phone( $get( 'phone' ), $get( 'country' ) ) );
	}

	/** Link lifetime in minutes, 60..1440 (default 60). */
	public static function expiry_minutes( $value ) {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}
		if ( ! is_numeric( $value ) ) {
			return self::EXPIRY_DEFAULT;
		}
		return max( self::EXPIRY_MIN, min( self::EXPIRY_MAX, (int) $value ) );
	}

	/** `wc-<order id>-<order key>[-<attempt>]`, only `[A-Za-z0-9_.:-]`, at most 128 characters. */
	public static function idempotency_key( $order_id, $order_key, $attempt = 1 ) {
		$suffix = (int) $attempt > 1 ? '-' . (int) $attempt : '';
		$base   = 'wc-' . (int) $order_id . '-' . preg_replace( '/[^A-Za-z0-9_.:-]+/', '', (string) $order_key );
		return substr( $base, 0, self::IDEMPOTENCY_MAX - strlen( $suffix ) ) . $suffix;
	}

	public static function is_idempotency_key( $key ) {
		return is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_.:-]{1,128}$/', $key );
	}

	/**
	 * Body of `POST /store/checkout-links`; null when the order cannot be paid with a link (amount or currency).
	 * The order currency is only checked here (COP/USD): the connection fixes the link currency.
	 *
	 * @param array $order   id, number, total, currency, store_name, return_url, billing{first_name,last_name,email,phone,country}.
	 * @param array $options expiry_minutes, include_payer (default true), include_store_name (default true), include_return_url (default true),
	 *                       method (1.3.6: YAPPY / CARD of a separate checkout method; null = every method of the connection).
	 * @return array|null
	 */
	public static function build( array $order, array $options ) {
		$amount   = self::amount( isset( $order['total'] ) ? $order['total'] : null );
		$currency = isset( $order['currency'] ) ? strtoupper( (string) $order['currency'] ) : '';
		$id       = isset( $order['id'] ) ? (int) $order['id'] : 0;
		if ( null === $amount || ! in_array( $currency, self::SUPPORTED_CURRENCY, true ) || $id <= 0 ) {
			return null;
		}
		$number = isset( $order['number'] ) && '' !== (string) $order['number'] ? $order['number'] : $id;
		$body   = array(
			'amount'             => $amount,
			'order_reference'    => (string) $id,
			'concept'            => self::concept( $number, isset( $order['store_name'] ) ? $order['store_name'] : '', ! isset( $options['include_store_name'] ) || $options['include_store_name'] ),
			'language'           => 'es',
			'expires_in_minutes' => self::expiry_minutes( isset( $options['expiry_minutes'] ) ? $options['expiry_minutes'] : null ),
		);
		$return_url  = isset( $order['return_url'] ) && is_string( $order['return_url'] ) ? $order['return_url'] : '';
		$with_return = ! isset( $options['include_return_url'] ) || $options['include_return_url'];
		if ( $with_return && '' !== $return_url && strlen( $return_url ) <= self::RETURN_URL_MAX && preg_match( '~^https?://~i', $return_url ) ) {
			$body['return_url'] = $return_url;
		}
		if ( isset( $options['method'] ) && is_string( $options['method'] ) && '' !== $options['method'] ) {
			$body['method'] = $options['method']; // The link offers only the channels with this method (API `woocommerce-separate-methods` S2).
		}
		if ( ! isset( $options['include_payer'] ) || $options['include_payer'] ) {
			$payer = self::payer( isset( $order['billing'] ) && is_array( $order['billing'] ) ? $order['billing'] : array() );
			if ( $payer ) {
				$body['payer'] = $payer;
			}
		}
		return $body;
	}

	/** Control characters become spaces, whitespace collapses, invalid UTF-8 becomes empty. */
	private static function clean_text( $text ) {
		if ( '' === $text || ! preg_match( '//u', $text ) ) {
			return '';
		}
		$text = preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]+/u', ' ', $text );
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}

	/** First `$max` characters (not bytes). */
	private static function cut( $text, $max ) {
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) || count( $chars ) <= $max ) {
			return $text;
		}
		return rtrim( implode( '', array_slice( $chars, 0, $max ) ) );
	}
}
