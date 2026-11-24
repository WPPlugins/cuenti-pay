<?php
/**
 * Secrets at rest (store key, webhook secret): AES-256-GCM through openssl, pure (the key is passed in).
 *
 * Blob: `cp1:` + base64(IV 12 bytes | tag 16 bytes | ciphertext). The field name is the AAD, so a value copied into
 * another field does not decrypt. Key = SHA-256 of `wp_salt('auth') . '|cuenti-pay|v1'` (see `derive_key`): a site whose
 * salts change can no longer read the values and is treated as disconnected.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Crypto {

	const CIPHER  = 'aes-256-gcm';
	const PREFIX  = 'cp1:';
	const IV_LEN  = 12;
	const TAG_LEN = 16;

	public static function available() {
		return function_exists( 'openssl_encrypt' ) && in_array( self::CIPHER, array_map( 'strtolower', openssl_get_cipher_methods() ), true );
	}

	/** 32-byte key from the site salt. */
	public static function derive_key( $salt ) {
		return hash( 'sha256', (string) $salt . '|cuenti-pay|v1', true );
	}

	/** @return string|null The blob, or null when encryption is not possible. */
	public static function encrypt( $plaintext, $key, $field ) {
		if ( ! is_string( $plaintext ) || ! is_string( $key ) || 32 !== strlen( $key ) || ! self::available() ) {
			return null;
		}
		$iv         = random_bytes( self::IV_LEN );
		$tag        = '';
		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, (string) $field, self::TAG_LEN );
		if ( false === $ciphertext || self::TAG_LEN !== strlen( $tag ) ) {
			return null;
		}
		return self::PREFIX . base64_encode( $iv . $tag . $ciphertext );
	}

	/** @return string|null The plaintext, or null for anything that does not authenticate (tampered, other key or field). */
	public static function decrypt( $blob, $key, $field ) {
		if ( ! is_string( $blob ) || 0 !== strpos( $blob, self::PREFIX ) || ! is_string( $key ) || 32 !== strlen( $key ) || ! self::available() ) {
			return null;
		}
		$raw = base64_decode( substr( $blob, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) < self::IV_LEN + self::TAG_LEN ) {
			return null;
		}
		$iv         = substr( $raw, 0, self::IV_LEN );
		$tag        = substr( $raw, self::IV_LEN, self::TAG_LEN );
		$ciphertext = (string) substr( $raw, self::IV_LEN + self::TAG_LEN );
		$plaintext  = openssl_decrypt( $ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, (string) $field );
		return false === $plaintext ? null : $plaintext;
	}
}
