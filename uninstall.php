<?php
/**
 * Releases the connection at Cuenti (best effort, `POST <api_base>/store/disconnect`, 5 s) and removes everything the
 * plugin stored: the connection (encrypted store key and webhook secret), the settings, the pending connect attempt, the
 * order locks and the 5-minute cron. Order meta stays (it belongs to the orders).
 *
 * @package CuentiPay
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/pure/class-cuenti-pay-crypto.php';
require_once __DIR__ . '/includes/pure/class-cuenti-pay-connect-url.php';

$cuenti_pay_connection = get_option( 'cuenti_pay_connection', null );
if ( is_array( $cuenti_pay_connection ) && isset( $cuenti_pay_connection['store_key_enc'], $cuenti_pay_connection['api_base'] ) ) {
	$cuenti_pay_base = Cuenti_Pay_Connect_Url::normalize_base( $cuenti_pay_connection['api_base'], defined( 'WP_DEBUG' ) && WP_DEBUG );
	$cuenti_pay_key  = Cuenti_Pay_Crypto::decrypt(
		$cuenti_pay_connection['store_key_enc'],
		Cuenti_Pay_Crypto::derive_key( wp_salt( 'auth' ) ),
		'store_key'
	);
	if ( null !== $cuenti_pay_base && is_string( $cuenti_pay_key ) && '' !== $cuenti_pay_key ) {
		// The answer does not matter: the plugin forgets the connection either way.
		wp_remote_post(
			$cuenti_pay_base . '/store/disconnect',
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $cuenti_pay_key,
				),
				'body'        => '{}',
			)
		);
	}
	unset( $cuenti_pay_key );
}

delete_option( 'cuenti_pay_connection' );
delete_option( 'cuenti_pay_connection_invalid' );
delete_option( 'woocommerce_cuenti_pay_settings' );
wp_clear_scheduled_hook( 'cuenti_pay_reconcile' );

global $wpdb;
$cuenti_pay_patterns = array(
	$wpdb->esc_like( '_transient_cuenti_pay_' ) . '%',
	$wpdb->esc_like( '_transient_timeout_cuenti_pay_' ) . '%',
	$wpdb->esc_like( 'cuenti_pay_lock_' ) . '%',
);
foreach ( $cuenti_pay_patterns as $cuenti_pay_pattern ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $cuenti_pay_pattern ) );
}
delete_transient( 'cuenti_pay_connect_pending' ); // Also when transients live in an object cache.
