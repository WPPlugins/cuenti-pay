<?php
/**
 * PKCE S256 (RFC 7636 / RFC 9700) and the domain proof of `/wp-json/cuenti-pay/v1/verify` (pure: no WordPress calls).
 * Design §6.4: during the exchange Cuenti POSTs `{"challenge": "<base64url>"}` to the site and expects
 * `{"proof": hex(HMAC-SHA256(key = code_verifier, msg = challenge))}`. The verifier itself never leaves the site except in
 * the exchange body.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Pkce {

	/** 64 characters of `[A-Za-z0-9_-]` (48 random bytes, 384 bits): inside RFC 7636's 43..128 of `[A-Za-z0-9-._~]`. */
	public static function generate_verifier() {
		return self::base64url( random_bytes( 48 ) );
	}

	public static function is_valid_verifier( $verifier ) {
		return is_string( $verifier ) && 1 === preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier );
	}

	/** `code_challenge` = base64url-no-padding(SHA-256(verifier)); null for an invalid verifier. */
	public static function challenge( $verifier ) {
		if ( ! self::is_valid_verifier( $verifier ) ) {
			return null;
		}
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/** The challenge Cuenti sends: 16..128 base64url characters without padding. */
	public static function is_valid_challenge( $challenge ) {
		return is_string( $challenge ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $challenge );
	}

	/** Lowercase hex HMAC-SHA256 keyed by the verifier; null when either input has another shape. */
	public static function proof( $verifier, $challenge ) {
		if ( ! self::is_valid_verifier( $verifier ) || ! self::is_valid_challenge( $challenge ) ) {
			return null;
		}
		return hash_hmac( 'sha256', $challenge, $verifier );
	}

	/**
	 * The pending connect attempt (transient `cuenti_pay_connect_pending`) when it is complete and younger than `$ttl`.
	 *
	 * @param mixed $pending array{state, verifier, user_id, created} or anything else.
	 * @return array|null
	 */
	public static function valid_pending( $pending, $now, $ttl ) {
		if ( ! is_array( $pending ) || ! isset( $pending['state'], $pending['verifier'], $pending['user_id'], $pending['created'] ) ) {
			return null;
		}
		if ( ! is_string( $pending['state'] ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $pending['state'] )
			|| ! self::is_valid_verifier( $pending['verifier'] ) || ! is_int( $pending['created'] ) ) {
			return null;
		}
		$age = (int) $now - $pending['created'];
		return $age >= 0 && $age <= (int) $ttl ? $pending : null;
	}

	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
