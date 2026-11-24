<?php
/**
 * HTTP client of the Cuenti store API `/api/v1/store/*` (design §6.2; wp_remote_*: 15 s timeout, no redirects, https-only base).
 * The store key goes ONLY in `Authorization: Bearer cps_...`.
 *
 * Every call answers `array{status:int, body:array|null, code:string|null}`: `status` 0 = network failure,
 * `code` = the API error code (`error.code`) when there is one. A `401 STORE_KEY_INVALID` on a keyed call forgets the
 * connection (Cuenti no longer knows the key) and raises the admin notice.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Api {

	const TIMEOUT = 15;

	/** `POST <portal>/api/v1/store/connect/exchange {code, state, code_verifier}` (no key). Cuenti checks the domain proof meanwhile. */
	public static function exchange( $portal_base, $code, $state, $code_verifier ) {
		return self::request(
			'POST',
			$portal_base . '/api/v1/store/connect/exchange',
			null,
			array(
				'code'          => $code,
				'state'         => $state,
				'code_verifier' => $code_verifier,
			)
		);
	}

	/** `POST <api_base>/store/disconnect` with the store key. */
	public static function disconnect( array $connection ) {
		return self::request( 'POST', $connection['api_base'] . '/store/disconnect', $connection['store_key'], new stdClass() );
	}

	/** `POST <api_base>/store/checkout-links` with an Idempotency-Key. */
	public static function create_link( array $connection, array $body, $idempotency_key ) {
		if ( ! Cuenti_Pay_Payload::is_idempotency_key( $idempotency_key ) ) {
			return array( 'status' => 0, 'body' => null, 'code' => 'IDEMPOTENCY_KEY_INVALID' );
		}
		return self::request( 'POST', $connection['api_base'] . '/store/checkout-links', $connection['store_key'], $body, array( 'Idempotency-Key' => $idempotency_key ) );
	}

	/** `GET <api_base>/store/checkout-links/<id>` (only the links this store created). */
	public static function get_link( array $connection, $link_id ) {
		if ( ! is_string( $link_id ) || ! preg_match( '/^lnk_[A-Za-z0-9]{4,64}$/', $link_id ) ) {
			return array( 'status' => 0, 'body' => null, 'code' => 'LINK_ID_INVALID' );
		}
		return self::request( 'GET', $connection['api_base'] . '/store/checkout-links/' . rawurlencode( $link_id ), $connection['store_key'] );
	}

	/** `POST <api_base>/store/checkout-links/<id>/cancel` (empty body; 200 = the link view, 404 = not this store's link). */
	public static function cancel_link( array $connection, $link_id ) {
		if ( ! is_string( $link_id ) || ! preg_match( '/^lnk_[A-Za-z0-9]{4,64}$/', $link_id ) ) {
			return array( 'status' => 0, 'body' => null, 'code' => 'LINK_ID_INVALID' );
		}
		return self::request( 'POST', $connection['api_base'] . '/store/checkout-links/' . rawurlencode( $link_id ) . '/cancel', $connection['store_key'], new stdClass() );
	}

	private static function request( $method, $url, $store_key = null, $body = null, array $extra_headers = array() ) {
		$headers = array_merge(
			array(
				'Accept'     => 'application/json',
				'User-Agent' => 'CuentiPayWooCommerce/' . CUENTI_PAY_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
			),
			$extra_headers
		);
		if ( null !== $store_key ) {
			$headers['Authorization'] = 'Bearer ' . $store_key;
		}
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers,
			'sslverify'   => true,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			Cuenti_Pay_Logger::error( sprintf( 'HTTP %s %s failed: %s', $method, self::path_of( $url ), $response->get_error_code() ) );
			return array( 'status' => 0, 'body' => null, 'code' => 'NETWORK_ERROR' );
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : null;
		$code    = null;
		if ( $status >= 400 ) {
			$code = isset( $decoded['error']['code'] ) && is_string( $decoded['error']['code'] ) ? $decoded['error']['code'] : 'HTTP_' . $status;
			Cuenti_Pay_Logger::debug( sprintf( 'HTTP %s %s answered %d %s', $method, self::path_of( $url ), $status, $code ) );
			if ( null !== $store_key && 401 === $status && 'STORE_KEY_INVALID' === $code ) {
				Cuenti_Pay_Logger::error( 'Cuenti refused the store key (STORE_KEY_INVALID): connection forgotten' );
				Cuenti_Pay_Connection::mark_invalid();
			}
		}
		return array( 'status' => $status, 'body' => $decoded, 'code' => $code );
	}

	/** Path only (no host, no query) for logs. */
	private static function path_of( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		return is_string( $path ) ? $path : '';
	}
}
