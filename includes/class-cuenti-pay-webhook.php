<?php
/**
 * REST route `POST /wp-json/cuenti-pay/v1/webhook` (design §6.5, thin webhook). The signature is the only authentication:
 * a bad one is `401` without detail. The body `{id, type: "payment.accepted", data: {link_id}}` only says WHICH link to
 * read: the order is decided from `GET /store/checkout-links/:id`, never from the body, so a stolen webhook secret
 * cannot mark an order paid. The order is found by ANY link it ever had (a replaced link still finds it). `200` once
 * handled; `503` when the link could not be read or the order stayed locked (Cuenti retries; the 5-minute cron also
 * covers it).
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Webhook {

	const MAX_BODY = 65536;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_rest_route(
			'cuenti-pay/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Authenticated by the HMAC signature inside the handler.
			)
		);
	}

	public static function handle( WP_REST_Request $request ) {
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY ) {
			return new WP_REST_Response( array( 'ok' => false ), 413 );
		}
		$connection = Cuenti_Pay_Connection::get();
		$verdict    = null === $connection
			? 'mismatch'
			: Cuenti_Pay_Signature::verify( $request->get_header( 'cuenti_signature' ), $raw, $connection['webhook_secret'], time() );
		if ( 'ok' !== $verdict ) {
			Cuenti_Pay_Logger::debug( 'Webhook refused: ' . $verdict );
			return new WP_REST_Response( array( 'ok' => false ), 401 );
		}

		$event   = json_decode( $raw, true );
		$event   = is_array( $event ) ? $event : array();
		$link_id = Cuenti_Pay_Status::webhook_link_id( $event );
		if ( null === $link_id ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}
		$order = Cuenti_Pay_Orders::find_by_link( $link_id );
		if ( null === $order ) {
			Cuenti_Pay_Logger::debug( sprintf( 'Webhook for link %s: no order', $link_id ) );
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}
		if ( in_array( Cuenti_Pay_Orders::reconcile( $order, 'webhook', $link_id ), array( 'error', 'busy' ), true ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 503 );
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
