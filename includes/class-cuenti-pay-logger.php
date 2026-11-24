<?php
/**
 * Logging through `wc_get_logger()` (source `cuenti-pay`). Messages carry ids and codes only: never a token, secret,
 * connection code, payer data or a response body. Debug lines only when «Registro de depuración» is on; errors always.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Logger {

	const SOURCE = 'cuenti-pay';

	public static function debug( $message ) {
		$settings = get_option( 'woocommerce_cuenti_pay_settings', array() );
		if ( is_array( $settings ) && isset( $settings['debug'] ) && 'yes' === $settings['debug'] ) {
			self::write( 'debug', $message );
		}
	}

	public static function error( $message ) {
		self::write( 'error', $message );
	}

	private static function write( $level, $message ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log( $level, (string) $message, array( 'source' => self::SOURCE ) );
	}
}
