<?php
/**
 * One-click connection helpers (pure: no WordPress calls). Design §6.4 (PKCE S256 + domain proof), §6.7.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Connect_Url {

	const DEFAULT_PORTAL = 'https://app-paylite.cuenti.co';
	const LOCAL_HOSTS    = array( 'localhost', '127.0.0.1' );

	/** 32 random URL-safe characters (192 bits). */
	public static function generate_state() {
		return rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' );
	}

	/** The API accepts a state of 16..128 characters of `[A-Za-z0-9_-]`. */
	public static function is_valid_state( $state ) {
		return is_string( $state ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $state );
	}

	/** `<portal>/conectar/woocommerce?site_url=&return_url=&state=&code_challenge=&code_challenge_method=S256` (RFC 3986). */
	public static function connect_url( $portal, $site_url, $return_url, $state, $code_challenge ) {
		return rtrim( $portal, '/' ) . '/conectar/woocommerce?' . http_build_query(
			array(
				'site_url'              => $site_url,
				'return_url'            => $return_url,
				'state'                 => $state,
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Admin callback / pasted code check.
	 *
	 * @return string 'ok' | 'state_missing' | 'state_mismatch' | 'code_invalid'
	 */
	public static function check_callback( $expected_state, $received_state, $code ) {
		if ( ! self::is_valid_state( $expected_state ) ) {
			return 'state_missing';
		}
		if ( ! is_string( $received_state ) || ! hash_equals( $expected_state, $received_state ) ) {
			return 'state_mismatch';
		}
		return null === self::clean_code( $code ) ? 'code_invalid' : 'ok';
	}

	/** Connection code `ccc_...` without surrounding whitespace; null when it has another shape. */
	public static function clean_code( $code ) {
		if ( ! is_string( $code ) ) {
			return null;
		}
		$code = trim( $code );
		return 1 === preg_match( '/^ccc_[A-Za-z0-9]{16,64}$/', $code ) ? $code : null;
	}

	/** Portal origin: the override (constant `CUENTI_PAY_PORTAL_URL`) or the default; null when the override is not allowed. */
	public static function portal_base( $configured, $debug ) {
		$configured = is_string( $configured ) ? trim( $configured ) : '';
		return self::normalize_base( '' === $configured ? self::DEFAULT_PORTAL : $configured, $debug );
	}

	/**
	 * https URL without user-info, query or fragment, returned without the trailing slash.
	 * `http://localhost` and `http://127.0.0.1` only when `$debug` (WP_DEBUG) is true.
	 *
	 * @return string|null
	 */
	public static function normalize_base( $url, $debug ) {
		if ( ! is_string( $url ) || strlen( $url ) > 500 ) {
			return null;
		}
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $debug && in_array( $host, self::LOCAL_HOSTS, true ) ) ) {
			return null;
		}
		if ( ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		if ( '' !== $path && ! preg_match( '#^(/[A-Za-z0-9._~-]+)+$#', $path ) ) {
			return null;
		}
		return $scheme . '://' . $host . $port . $path;
	}

	/**
	 * Answer of `POST /api/v1/store/connect/exchange` (design §6.4) -> the connection (secrets still in clear: the caller
	 * encrypts them before storing); null when anything is missing or unsafe.
	 *
	 * @param array $body  Decoded JSON answer.
	 * @param bool  $debug WP_DEBUG.
	 * @param int   $now   Unix time stored as `connected_at`.
	 * @return array|null
	 */
	public static function parse_exchange( array $body, $debug, $now ) {
		$string = function ( $value, $pattern ) {
			return is_string( $value ) && 1 === preg_match( $pattern, $value );
		};
		if ( ! isset( $body['connection_id'], $body['api_base'], $body['store_key'], $body['webhook_secret'], $body['branch'], $body['currency'], $body['site_url'], $body['limits'] ) ) {
			return null;
		}
		$api_base = self::normalize_base( $body['api_base'], $debug );
		$branch   = $body['branch'];
		if ( null === $api_base
			|| ! $string( $body['connection_id'], '/^cco_[A-Za-z0-9]{4,64}$/' )
			|| ! $string( $body['store_key'], '/^cps_[A-Za-z0-9_-]{43}$/' )
			|| ! $string( $body['webhook_secret'], '/^whsec_[A-Za-z0-9_-]{16,128}$/' )
			|| ! is_array( $branch ) || ! isset( $branch['code'], $branch['name'] )
			|| ! $string( $branch['code'], '/^[A-Za-z0-9_-]{1,20}$/' ) || ! is_string( $branch['name'] )
			|| ! in_array( $body['currency'], array( 'COP', 'USD' ), true )
			|| ( isset( $body['merchant_name'] ) && ! is_string( $body['merchant_name'] ) ) || ! is_string( $body['site_url'] )
			|| ! is_array( $body['limits'] ) ) {
			return null;
		}
		$endpoint = isset( $body['webhook_endpoint_id'] ) && $string( $body['webhook_endpoint_id'], '/^[A-Za-z0-9_-]{1,64}$/' ) ? $body['webhook_endpoint_id'] : null;
		$limits   = $body['limits'];
		return array(
			'connection_id'       => $body['connection_id'],
			'api_base'            => $api_base,
			'store_key'           => $body['store_key'],
			'webhook_secret'      => $body['webhook_secret'],
			'webhook_endpoint_id' => $endpoint,
			'branch_code'         => $branch['code'],
			'branch_name'         => substr( $branch['name'], 0, 200 ),
			'currency'            => $body['currency'],
			// A gateway account without a legal name (Yappy) answers null: stored as '' and shown without the name.
			'merchant_name'       => isset( $body['merchant_name'] ) ? substr( $body['merchant_name'], 0, 200 ) : '',
			'site_url'            => substr( $body['site_url'], 0, 2048 ),
			'limits'              => array(
				'max_amount_per_link' => self::limit_amount( isset( $limits['max_amount_per_link'] ) ? $limits['max_amount_per_link'] : null ),
				'max_amount_per_day'  => self::limit_amount( isset( $limits['max_amount_per_day'] ) ? $limits['max_amount_per_day'] : null ),
				'max_links_per_hour'  => self::limit_count( isset( $limits['max_links_per_hour'] ) ? $limits['max_links_per_hour'] : null ),
			),
			// S26: labels of the chosen channels' methods; an older Cuenti without the field = none (neutral description).
			'payment_methods'     => Cuenti_Pay_Description::parse_methods( isset( $body['payment_methods'] ) ? $body['payment_methods'] : null ),
			// 1.3.6: their codes (YAPPY, CARD…), which decide the separate checkout methods (Cuenti_Pay_Methods::separate_ids).
			'method_codes'        => Cuenti_Pay_Methods::parse_codes( isset( $body['payment_methods'] ) ? $body['payment_methods'] : null ),
			'connected_at'        => (int) $now,
		);
	}

	/** A limit amount (decimal string or number) as a plain decimal string, or null when unreadable. */
	private static function limit_amount( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			if ( ! is_finite( (float) $value ) || $value < 0 ) {
				return null;
			}
			$value = rtrim( rtrim( sprintf( '%.2f', $value ), '0' ), '.' );
		}
		return is_string( $value ) && 1 === preg_match( '/^[0-9]{1,15}(\.[0-9]{1,2})?$/', $value ) ? $value : null;
	}

	private static function limit_count( $value ) {
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,9}$/', $value ) ) {
			$value = (int) $value;
		}
		return is_int( $value ) && $value >= 0 ? $value : null;
	}

	/** «$5.000.000» (COP) / «US$2,000.50» (USD) for the settings page; null for anything else. */
	public static function format_amount( $amount, $currency ) {
		if ( ! is_string( $amount ) || 1 !== preg_match( '/^([0-9]{1,15})(?:\.([0-9]{1,2}))?$/', $amount, $m ) ) {
			return null;
		}
		$units = (float) $m[1];
		$cents = isset( $m[2] ) ? str_pad( $m[2], 2, '0' ) : '00';
		if ( 'COP' === $currency ) {
			return '$' . number_format( $units, 0, ',', '.' ) . ( '00' !== $cents ? ',' . $cents : '' );
		}
		if ( 'USD' === $currency ) {
			return 'US$' . number_format( $units, 0, '.', ',' ) . ( '00' !== $cents ? '.' . $cents : '' );
		}
		return null;
	}
}
