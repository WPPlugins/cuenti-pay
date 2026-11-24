<?php
/**
 * The stored connection (WP option `cuenti_pay_connection`, autoload off). Design §6.7.
 * The store key and the webhook secret are stored ENCRYPTED (`store_key_enc`, `webhook_secret_enc`, see Cuenti_Pay_Crypto);
 * `get()` returns them decrypted in memory only. A value that cannot be decrypted (salts changed, tampered row) = not
 * connected. They never leave this class except in the Authorization header / HMAC key.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Connection {

	const OPTION         = 'cuenti_pay_connection';
	const INVALID_OPTION = 'cuenti_pay_connection_invalid';
	const FORMAT         = 2;

	/** @var array|null|false Request cache: false = not read yet. */
	private static $cache = false;

	/** @return array|null The connection (secrets decrypted), or null when the store is not connected. */
	public static function get() {
		if ( false !== self::$cache ) {
			return self::$cache;
		}
		self::$cache = self::read();
		return self::$cache;
	}

	private static function read() {
		$value = get_option( self::OPTION, null );
		if ( ! is_array( $value ) ) {
			return null;
		}
		if ( isset( $value['token'] ) ) {
			// Format 1 kept a plaintext `cpk_` token (old contract, never in production): drop it, the store connects again.
			delete_option( self::OPTION );
			return null;
		}
		if ( ! isset( $value['format'], $value['store_key_enc'], $value['webhook_secret_enc'], $value['api_base'] ) || self::FORMAT !== $value['format'] ) {
			return null;
		}
		// Re-check the base on every read: a stored http base only works while WP_DEBUG is on.
		if ( null === Cuenti_Pay_Connect_Url::normalize_base( $value['api_base'], self::debug_mode() ) ) {
			return null;
		}
		$key            = self::key();
		$store_key      = Cuenti_Pay_Crypto::decrypt( $value['store_key_enc'], $key, 'store_key' );
		$webhook_secret = Cuenti_Pay_Crypto::decrypt( $value['webhook_secret_enc'], $key, 'webhook_secret' );
		if ( null === $store_key || null === $webhook_secret || '' === $store_key || '' === $webhook_secret ) {
			return null;
		}
		unset( $value['store_key_enc'], $value['webhook_secret_enc'] );
		$value['store_key']      = $store_key;
		$value['webhook_secret'] = $webhook_secret;
		return $value;
	}

	public static function is_connected() {
		return null !== self::get();
	}

	/**
	 * Stores a parsed exchange answer with its secrets encrypted.
	 *
	 * @return bool False when the secrets cannot be encrypted (nothing is stored).
	 */
	public static function save( array $connection ) {
		$key            = self::key();
		$store_key      = Cuenti_Pay_Crypto::encrypt( (string) $connection['store_key'], $key, 'store_key' );
		$webhook_secret = Cuenti_Pay_Crypto::encrypt( (string) $connection['webhook_secret'], $key, 'webhook_secret' );
		if ( null === $store_key || null === $webhook_secret ) {
			return false;
		}
		unset( $connection['store_key'], $connection['webhook_secret'] );
		$connection['format']             = self::FORMAT;
		$connection['store_key_enc']      = $store_key;
		$connection['webhook_secret_enc'] = $webhook_secret;
		delete_option( self::OPTION );
		add_option( self::OPTION, $connection, '', 'no' );
		delete_option( self::INVALID_OPTION );
		self::$cache = false;
		return true;
	}

	public static function forget() {
		delete_option( self::OPTION );
		self::$cache = false;
	}

	/** `401 STORE_KEY_INVALID`: Cuenti no longer knows this key. Forget it and tell the administrator. */
	public static function mark_invalid() {
		self::forget();
		update_option( self::INVALID_OPTION, 1, false );
	}

	public static function clear_invalid() {
		delete_option( self::INVALID_OPTION );
	}

	public static function was_invalidated() {
		return (bool) get_option( self::INVALID_OPTION, false );
	}

	/** S26: labels of the connection's payment methods (empty when not connected or sent by an older Cuenti). */
	public static function payment_methods() {
		$connection = self::get();
		return null !== $connection && isset( $connection['payment_methods'] ) && is_array( $connection['payment_methods'] )
			? array_values( array_filter( $connection['payment_methods'], 'is_string' ) )
			: array();
	}

	/** Connected currency (COP or USD) or null. */
	public static function currency() {
		$connection = self::get();
		return $connection ? $connection['currency'] : null;
	}

	public static function debug_mode() {
		return defined( 'WP_DEBUG' ) && WP_DEBUG;
	}

	/** Encryption key of this site (also used by uninstall.php through the same derivation). */
	public static function key() {
		return Cuenti_Pay_Crypto::derive_key( wp_salt( 'auth' ) );
	}
}
