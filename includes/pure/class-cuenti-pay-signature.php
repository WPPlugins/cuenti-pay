<?php
/**
 * Webhook signature check (pure: no WordPress calls).
 *
 * Header: `Cuenti-Signature: t=<unix seconds>,v1=<hex>[,v1=<hex>]` (two v1 values during a secret rotation).
 * Signed text: "<t>." . raw body, HMAC-SHA256 with the endpoint secret, lowercase hex.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Signature {

	const TOLERANCE = 300;

	/**
	 * @param string|null $header    Raw `Cuenti-Signature` value.
	 * @param string      $raw_body  Exact bytes received.
	 * @param string      $secret    Endpoint secret (`whsec_...`, used as is).
	 * @param int         $now       Current unix time.
	 * @param int         $tolerance Allowed clock distance in seconds, both directions.
	 * @return string 'ok' | 'malformed' | 'tolerance' | 'mismatch'
	 */
	public static function verify( $header, $raw_body, $secret, $now, $tolerance = self::TOLERANCE ) {
		if ( ! is_string( $header ) || '' === trim( $header ) ) {
			return 'malformed';
		}
		$timestamp  = null;
		$signatures = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) ) {
				continue;
			}
			list( $key, $value ) = $pair;
			if ( 't' === $key ) {
				if ( null !== $timestamp ) {
					return 'malformed';
				}
				$timestamp = $value;
			} elseif ( 'v1' === $key ) {
				$signatures[] = $value;
			}
		}
		if ( null === $timestamp || ! preg_match( '/^[0-9]{1,12}$/', $timestamp ) || empty( $signatures ) ) {
			return 'malformed';
		}
		foreach ( $signatures as $signature ) {
			if ( ! preg_match( '/^[0-9a-fA-F]{64}$/', $signature ) ) {
				return 'malformed';
			}
		}
		if ( abs( (int) $now - (int) $timestamp ) > (int) $tolerance ) {
			return 'tolerance';
		}
		if ( ! is_string( $secret ) || '' === $secret || ! is_string( $raw_body ) ) {
			return 'mismatch';
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
		$matched  = false;
		foreach ( $signatures as $signature ) {
			// Compare every value (no early exit) in constant time.
			if ( hash_equals( $expected, strtolower( $signature ) ) ) {
				$matched = true;
			}
		}
		return $matched ? 'ok' : 'mismatch';
	}
}
