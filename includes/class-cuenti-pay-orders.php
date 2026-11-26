<?php
/**
 * Orders: link creation at checkout, order lookup by link, applying a confirmation decision, status-read reconciliation
 * and the thank-you page. Design §4.3, §6.2, §6.5. An order is NEVER paid from the browser return alone, nor from a webhook
 * body: only the link status read from `GET /store/checkout-links/:id` decides (the signed webhook only says when to read).
 *
 * Every link an order ever had is kept (one meta row `_cuenti_pay_link` per link id), so a payment of a replaced link
 * still finds its order. A previous link is read before a new one is created: paid = the order is settled with it and no
 * new link is created; active with another amount = cancelled first (M1).
 *
 * Life cycle around a link (audit-p0-fixes S6, S7): the link remembers the connection that created it, and a link of
 * another connection (which this key cannot read) is never replaced by a second one; an order is never cancelled while
 * its link reports a payment in progress; cancelling the order in WooCommerce cancels its link; a payment that arrives for
 * a cancelled order puts it on hold with its own note.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Orders {

	const META_LINK_ID      = '_cuenti_pay_link_id';      // Current link.
	const META_LINK         = '_cuenti_pay_link';         // One row per link the order ever had.
	const META_LINK_URL     = '_cuenti_pay_link_url';
	const META_CREATED_AT   = '_cuenti_pay_link_created_at';
	const META_ATTEMPT      = '_cuenti_pay_link_attempt';
	const META_CONNECTION   = '_cuenti_pay_connection_id';
	const META_PAID_LINK    = '_cuenti_pay_paid_link';    // The link that completed the order.
	const META_HOLD         = '_cuenti_pay_hold';         // Why the plugin put the order on hold (the cron skips these).
	const META_DUPLICATE    = '_cuenti_pay_duplicate';    // One row per extra paid link already flagged.
	const META_LATE         = '_cuenti_pay_late_paid';    // The link whose payment arrived after the order was cancelled.
	const META_FOREIGN_NOTE = '_cuenti_pay_other_connection_note'; // The link already noted as "created by another connection".
	const META_METHOD       = '_cuenti_pay_method';       // 1.3.4: code of the method that paid (YAPPY, CARD, CLAVE…), for the ERP.
	const META_METHOD_LABEL = '_cuenti_pay_method_label'; // 1.3.4: its label (Yappy, Tarjeta, Clave…).
	const META_LINK_METHOD  = '_cuenti_pay_link_method';  // 1.3.6: the method the current link was limited to (YAPPY / CARD; '' = all).
	const THANKYOU_INTERVAL = 10;

	/** Store refusals the merchant should see on the order (code only): limits, hourly cap, connection paused. */
	const STORE_REFUSALS = array( 'STORE_LIMIT_EXCEEDED', 'STORE_RATE_LIMITED', 'STORE_PAUSED' );

	/** True while the plugin itself cancels an order because its link ended (the link needs no cancel then). */
	private static $cancelling = false;

	public static function init() {
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_order_cancelled' ), 10, 2 );
		add_action( 'woocommerce_before_thankyou', array( __CLASS__, 'before_thankyou' ) );
		foreach ( Cuenti_Pay_Methods::all_ids() as $gateway_id ) { // 1.3.5: a paid order may carry an own method id.
			add_action( 'woocommerce_thankyou_' . $gateway_id, array( __CLASS__, 'thankyou_message' ) );
		}
	}

	/**
	 * Creates (or reuses) the payment link of an order.
	 *
	 * @param string|null $method 1.3.6: the method a separate checkout method limits the link to (YAPPY / CARD); null = every method.
	 * @return array{ok: bool, url?: string, settled?: bool} `settled` = a previous link was already paid: no new link,
	 *               the customer goes to the order-received page.
	 */
	public static function start_payment( WC_Order $order, $expiry_minutes, $method = null ) {
		$method     = is_string( $method ) && '' !== $method ? $method : null;
		$connection = Cuenti_Pay_Connection::get();
		if ( null === $connection ) {
			return array( 'ok' => false );
		}
		$amount   = Cuenti_Pay_Payload::amount( $order->get_total() );
		$currency = $order->get_currency();
		$attempt  = max( 1, (int) $order->get_meta( self::META_ATTEMPT ) );

		$previous = (string) $order->get_meta( self::META_LINK_ID );
		if ( '' !== $previous ) {
			$prepared = self::prepare_previous( $order, $connection, $previous, (string) $amount, $currency, (string) $method );
			if ( 'reuse' === $prepared['step'] ) {
				Cuenti_Pay_Logger::debug( sprintf( 'Order %d reuses link %s', $order->get_id(), $previous ) );
				return array( 'ok' => true, 'url' => $prepared['url'] );
			}
			if ( 'settle' === $prepared['step'] ) {
				Cuenti_Pay_Logger::debug( sprintf( 'Order %d: link %s already paid, no new link', $order->get_id(), $previous ) );
				return array( 'ok' => true, 'url' => $order->get_checkout_order_received_url(), 'settled' => true );
			}
			if ( 'other_connection' === $prepared['step'] ) {
				// The link belongs to a previous connection: this key cannot read it and it may be paid. No second link.
				if ( (string) $order->get_meta( self::META_FOREIGN_NOTE ) !== $previous ) {
					$order->update_meta_data( self::META_FOREIGN_NOTE, $previous );
					/* translators: %s: payment link id. */
					$order->add_order_note( sprintf( __( 'Este pedido tiene un link de pago creado con una conexión anterior de Cuenti Pay (%s). No se creó un link nuevo para no cobrar dos veces. Revisa en Cuenti si ese link fue pagado; si no, el cliente debe hacer un pedido nuevo.', 'cuenti-pay' ), $previous ) );
					$order->save();
				}
				Cuenti_Pay_Logger::error( sprintf( 'Order %d: link %s belongs to another connection, no new link', $order->get_id(), $previous ) );
				return array( 'ok' => false );
			}
			if ( 'create' !== $prepared['step'] ) {
				Cuenti_Pay_Logger::error( sprintf( 'Order %d: previous link %s could not be checked, no new link', $order->get_id(), $previous ) );
				return array( 'ok' => false );
			}
			++$attempt;
		}

		$order_data = array(
			'id'         => $order->get_id(),
			'number'     => $order->get_order_number(),
			'total'      => $order->get_total(),
			'currency'   => $currency,
			'store_name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'return_url' => $order->get_checkout_order_received_url(),
			'billing'    => array(
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'email'      => $order->get_billing_email(),
				'phone'      => $order->get_billing_phone(),
				'country'    => $order->get_billing_country(),
			),
		);
		// Currency, channels and branch are fixed by the connection on Cuenti's side (design §6.2).
		$options = array( 'expiry_minutes' => $expiry_minutes, 'method' => $method );

		$code = null;
		for ( $try = 0; $try < 5; $try++ ) {
			$body = Cuenti_Pay_Payload::build( $order_data, $options );
			if ( null === $body ) {
				Cuenti_Pay_Logger::error( sprintf( 'Order %d cannot be paid with a link (amount or currency)', $order->get_id() ) );
				return array( 'ok' => false );
			}
			$key      = Cuenti_Pay_Payload::idempotency_key( $order->get_id(), $order->get_order_key(), $attempt );
			$response = Cuenti_Pay_Api::create_link( $connection, $body, $key );
			$link     = $response['body'];
			if ( in_array( $response['status'], array( 200, 201 ), true ) && is_array( $link ) && isset( $link['id'], $link['url'] )
				&& is_string( $link['id'] ) && preg_match( '/^lnk_[A-Za-z0-9]{4,64}$/', $link['id'] ) && self::is_payer_url( $link['url'] ) ) {
				$order->update_meta_data( self::META_LINK_ID, $link['id'] );
				$known = self::meta_values( $order, self::META_LINK );
				foreach ( array( $previous, $link['id'] ) as $kept ) { // $previous too: orders from before META_LINK existed.
					if ( '' !== $kept && ! in_array( $kept, $known, true ) ) {
						$order->add_meta_data( self::META_LINK, $kept, false );
						$known[] = $kept;
					}
				}
				$order->update_meta_data( self::META_LINK_URL, $link['url'] );
				$order->update_meta_data( self::META_CREATED_AT, gmdate( 'c' ) );
				$order->update_meta_data( self::META_ATTEMPT, $attempt );
				$order->update_meta_data( self::META_CONNECTION, $connection['connection_id'] );
				$order->update_meta_data( self::META_LINK_METHOD, (string) $method );
				/* translators: %s: payment link id. */
				$order->add_order_note( sprintf( __( 'Link de pago de Cuenti Pay creado (%s).', 'cuenti-pay' ), $link['id'] ) );
				$order->save();
				Cuenti_Pay_Logger::debug( sprintf( 'Order %d link %s created (attempt %d)', $order->get_id(), $link['id'], $attempt ) );
				return array( 'ok' => true, 'url' => $link['url'] );
			}
			$code = (string) $response['code'];
			if ( 0 === strpos( $code, 'PAYER_' ) && ! isset( $options['include_payer'] ) ) {
				$options['include_payer'] = false; // A payer field the API refuses: retry once without payer data.
				continue;
			}
			if ( 0 === strpos( $code, 'CONCEPT_' ) && ! isset( $options['include_store_name'] ) ) {
				$options['include_store_name'] = false;
				continue;
			}
			if ( 'RETURN_URL_NOT_ALLOWED' === $code && ! isset( $options['include_return_url'] ) ) {
				$options['include_return_url'] = false; // The order page lives on another host: pay without «Volver a la tienda».
				continue;
			}
			if ( 'IDEMPOTENCY_KEY_REUSED' === $code && $try < 3 ) {
				++$attempt; // The order changed since an earlier attempt: a new key for the new body.
				continue;
			}
			break;
		}
		Cuenti_Pay_Logger::error( sprintf( 'Order %d link creation failed: %s', $order->get_id(), $code ? $code : 'unknown' ) );
		if ( in_array( $code, self::STORE_REFUSALS, true ) ) {
			/* translators: %s: Cuenti error code. */
			$order->add_order_note( sprintf( __( 'Cuenti Pay no creó el link de pago (%s).', 'cuenti-pay' ), $code ) );
		}
		return array( 'ok' => false );
	}

	/**
	 * Reads the previous link and gets it out of the way (M1).
	 *
	 * @return array{step: string, url?: string} 'reuse' (+ url) | 'settle' | 'create' | 'other_connection' | 'unknown'.
	 */
	private static function prepare_previous( WC_Order $order, array $connection, $link_id, $amount, $currency, $method ) {
		// S6: a 404 means "create" only when the CURRENT connection created the link (meta written with the link).
		$same = Cuenti_Pay_Status::connection_matches( (string) $order->get_meta( self::META_CONNECTION ), (string) $connection['connection_id'] );
		$read = Cuenti_Pay_Api::get_link( $connection, $link_id );
		$step = Cuenti_Pay_Status::previous_link_step( $read['status'], $read['body'], $link_id, $amount, $currency, $same );
		if ( 'reuse' === $step ) {
			$url = (string) $order->get_meta( self::META_LINK_URL ); // The read carries no URL: the one stored at creation.
			// 1.3.6: the customer went back and chose another method (Yappy → Tarjeta): the link of the other method is replaced.
			$same_method = (string) $order->get_meta( self::META_LINK_METHOD ) === $method;
			if ( $same_method && self::is_payer_url( $url ) ) {
				return array( 'step' => 'reuse', 'url' => $url );
			}
			$step = 'cancel';
		}
		if ( 'cancel' === $step ) {
			$cancel = Cuenti_Pay_Api::cancel_link( $connection, $link_id );
			if ( 404 === $cancel['status'] || ( 200 === $cancel['status'] && is_array( $cancel['body'] ) && isset( $cancel['body']['status'] ) && 'cancelled' === $cancel['body']['status'] ) ) {
				Cuenti_Pay_Logger::debug( sprintf( 'Order %d: previous link %s cancelled', $order->get_id(), $link_id ) );
				return array( 'step' => 'create' );
			}
			// Not cancelled (paid meanwhile, or an error): read once more and decide from that.
			$read = Cuenti_Pay_Api::get_link( $connection, $link_id );
			$step = Cuenti_Pay_Status::previous_link_step( $read['status'], $read['body'], $link_id, $amount, $currency, $same );
			if ( ! in_array( $step, array( 'settle', 'create' ), true ) ) {
				return array( 'step' => 'unknown' );
			}
		}
		if ( 'settle' === $step ) {
			$decision = Cuenti_Pay_Status::from_link( $read['body'], $amount, $currency );
			if ( ! self::apply( $order, $decision, 'checkout', $link_id ) ) {
				return array( 'step' => 'unknown' );
			}
		}
		return array( 'step' => $step );
	}

	private static function is_payer_url( $url ) {
		if ( ! is_string( $url ) || strlen( $url ) > 2048 ) {
			return false;
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		return 'https' === $scheme || ( 'http' === $scheme && Cuenti_Pay_Connection::debug_mode() && in_array( $host, Cuenti_Pay_Connect_Url::LOCAL_HOSTS, true ) );
	}

	/** Values of a multi-row meta key. */
	private static function meta_values( WC_Order $order, $key ) {
		$values = array();
		foreach ( $order->get_meta( $key, false ) as $meta ) {
			if ( is_object( $meta ) && isset( $meta->value ) && is_string( $meta->value ) ) {
				$values[] = $meta->value;
			}
		}
		return $values;
	}

	/** The Cuenti Pay order of a link (current or replaced), or null. */
	public static function find_by_link( $link_id ) {
		foreach ( array( self::META_LINK, self::META_LINK_ID ) as $key ) { // META_LINK_ID: orders created before META_LINK existed.
			$orders = wc_get_orders(
				array(
					'limit'          => 1,
					'type'           => 'shop_order',
					'payment_method' => Cuenti_Pay_Methods::all_ids(), // 1.3.5: also the paid orders moved to an own method.
					'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => $link_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'return'         => 'objects',
				)
			);
			if ( ! empty( $orders ) && $orders[0] instanceof WC_Order ) {
				return $orders[0];
			}
		}
		return null;
	}

	/** Order total and currency as the comparison wants them. */
	public static function money_of( WC_Order $order ) {
		return array( (string) Cuenti_Pay_Payload::amount( $order->get_total() ), $order->get_currency() );
	}

	/**
	 * Reads a link of the order (default: the current one) and applies it (webhook, thank-you page and cron).
	 *
	 * @return string The decision's action, 'error' (read failed: retry later) or 'busy' (order lock held).
	 */
	public static function reconcile( WC_Order $order, $source, $link_id = null ) {
		$connection = Cuenti_Pay_Connection::get();
		$link_id    = null !== $link_id ? (string) $link_id : (string) $order->get_meta( self::META_LINK_ID );
		if ( null === $connection || '' === $link_id ) {
			return 'error';
		}
		$response = Cuenti_Pay_Api::get_link( $connection, $link_id );
		if ( 200 !== $response['status'] || ! is_array( $response['body'] ) || ! isset( $response['body']['id'] ) || $response['body']['id'] !== $link_id ) {
			// A paused store (403 STORE_PAUSED) still reads; any failure is retried by the webhook retry or the cron.
			Cuenti_Pay_Logger::debug( sprintf( 'Order %d status read of %s failed: %s', $order->get_id(), $link_id, (string) $response['code'] ) );
			return 'error';
		}
		list( $amount, $currency ) = self::money_of( $order );
		$decision                  = Cuenti_Pay_Status::from_link( $response['body'], $amount, $currency );
		if ( ! self::apply( $order, $decision, $source, $link_id ) ) {
			return 'busy';
		}
		if ( $link_id === (string) $order->get_meta( self::META_LINK_ID ) && Cuenti_Pay_Status::should_close_link( $order->get_status(), $response['body'] ) ) {
			// The order was cancelled in WooCommerce and its link is still payable (the cancel failed then): close it now, quietly.
			self::close_link( $order, $connection, $link_id, $source, false );
		}
		return $decision['action'];
	}

	/**
	 * `woocommerce_order_status_cancelled` (by hand, or WooCommerce's unpaid-order timeout): the order's link must not stay
	 * payable. Best effort; a failure leaves an order note. Skipped when the plugin itself cancelled the order because the
	 * link had already ended.
	 */
	public static function on_order_cancelled( $order_id, $order = null ) {
		if ( self::$cancelling ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! Cuenti_Pay_Methods::is_cuenti_pay( $order->get_payment_method() ) ) {
			return;
		}
		$link_id = (string) $order->get_meta( self::META_LINK_ID );
		if ( '' === $link_id || '' !== (string) $order->get_meta( self::META_PAID_LINK ) ) {
			return;
		}
		$connection = Cuenti_Pay_Connection::get();
		if ( null === $connection ) {
			/* translators: %s: payment link id. */
			$order->add_order_note( sprintf( __( 'Cuenti Pay no pudo anular el link de pago de este pedido (%s) porque la tienda no está conectada. Anúlalo en Cuenti para que no se pueda pagar.', 'cuenti-pay' ), $link_id ) );
			return;
		}
		if ( ! Cuenti_Pay_Status::connection_matches( (string) $order->get_meta( self::META_CONNECTION ), (string) $connection['connection_id'] ) ) {
			// A link of a previous connection: Cuenti cancelled it when that connection was closed.
			Cuenti_Pay_Logger::debug( sprintf( 'Order %d cancelled: link %s belongs to another connection', $order->get_id(), $link_id ) );
			return;
		}
		self::close_link( $order, $connection, $link_id, 'order_cancelled', true );
	}

	/**
	 * Cancels the link of a cancelled order through the store API and acts on the answer: closed = nothing else; a payment in
	 * progress = a note (the cron keeps reading it); already paid = the paid link is read and applied (order on hold);
	 * failure = a note when `$with_notes` (the cron retries quietly).
	 */
	private static function close_link( WC_Order $order, array $connection, $link_id, $source, $with_notes ) {
		$cancel  = Cuenti_Pay_Api::cancel_link( $connection, $link_id );
		$outcome = Cuenti_Pay_Status::link_close_outcome( $cancel['status'], $cancel['body'], $cancel['code'], $link_id );
		Cuenti_Pay_Logger::debug( sprintf( 'Order %d link %s close by %s: %s', $order->get_id(), $link_id, $source, $outcome ) );
		if ( 'paid' === $outcome ) {
			self::reconcile( $order, $source, $link_id );
			return;
		}
		if ( ! $with_notes ) {
			return;
		}
		if ( 'in_progress' === $outcome ) {
			/* translators: %s: payment link id. */
			$order->add_order_note( sprintf( __( 'Se anuló el link de pago de Cuenti Pay (%s), pero había un pago en curso. Si la pasarela lo aprueba, el pedido quedará en espera para que lo revises.', 'cuenti-pay' ), $link_id ) );
		} elseif ( 'failed' === $outcome ) {
			/* translators: 1: payment link id, 2: error code. */
			$order->add_order_note( sprintf( __( 'Cuenti Pay no pudo anular el link de pago de este pedido (%1$s, %2$s). Se intentará de nuevo; si quieres, anúlalo en Cuenti.', 'cuenti-pay' ), $link_id, '' !== (string) $cancel['code'] ? (string) $cancel['code'] : 'HTTP_' . (int) $cancel['status'] ) );
		}
	}

	/**
	 * Applies a decision about one link once (option lock against the webhook / thank-you / cron racing on the same
	 * order; a busy lock is retried once after 1 second).
	 *
	 * @return bool False only when the lock stayed busy (nothing decided: the caller retries later).
	 */
	public static function apply( WC_Order $order, array $decision, $source, $link_id ) {
		if ( in_array( $decision['action'], array( Cuenti_Pay_Status::WAIT, Cuenti_Pay_Status::IGNORE ), true ) ) {
			return true;
		}
		$lock = 'cuenti_pay_lock_' . $order->get_id();
		if ( ! self::acquire( $lock ) ) {
			sleep( 1 );
			if ( ! self::acquire( $lock ) ) {
				Cuenti_Pay_Logger::debug( sprintf( 'Order %d busy, %s of %s skipped', $order->get_id(), $source, $link_id ) );
				return false;
			}
		}
		try {
			$order = wc_get_order( $order->get_id() );
			if ( $order instanceof WC_Order ) {
				self::apply_locked( $order, $decision, $source, (string) $link_id );
			}
		} finally {
			delete_option( $lock );
		}
		return true;
	}

	private static function apply_locked( WC_Order $order, array $decision, $source, $link_id ) {
		$current     = (string) $order->get_meta( self::META_LINK_ID );
		$transaction = is_string( $decision['transaction_id'] ) ? sanitize_text_field( $decision['transaction_id'] ) : '';

		if ( Cuenti_Pay_Status::CANCEL === $decision['action'] ) {
			// Only the current link ends the order; a replaced link that ended changes nothing.
			if ( $link_id === $current && $order->has_status( 'pending' ) ) {
				self::$cancelling = true; // The link already ended: `on_order_cancelled` has nothing to cancel.
				try {
					$order->update_status( 'cancelled', self::note_for( $decision['reason'], $transaction ) );
				} finally {
					self::$cancelling = false;
				}
				Cuenti_Pay_Logger::debug( sprintf( 'Order %d cancel (%s) by %s', $order->get_id(), $decision['reason'], $source ) );
			}
			return;
		}

		// COMPLETE or ON_HOLD: the link is paid.
		if ( in_array( $link_id, self::meta_values( $order, self::META_DUPLICATE ), true ) || (string) $order->get_meta( self::META_LATE ) === $link_id ) {
			return; // Already flagged (extra payment, or paid after the order was cancelled): a person decides, it never completes the order later.
		}
		$paid_by = (string) $order->get_meta( self::META_PAID_LINK );
		if ( $order->is_paid() || '' !== $paid_by ) {
			// A paid link already completed it, even if the order was moved since (on hold for a duplicate, by hand).
			$state = 'paid';
		} elseif ( $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			$state = 'cancelled';
		} else {
			$state = 'open';
		}
		$outcome = Cuenti_Pay_Status::paid_link_outcome(
			$state,
			$paid_by,
			(string) $order->get_transaction_id(),
			$current,
			$link_id,
			$transaction
		);
		if ( 'noop' === $outcome ) {
			return;
		}
		if ( 'late_payment' === $outcome ) {
			// The order was cancelled (stock released) and its own link was paid afterwards: a person decides, never auto-complete.
			$order->update_meta_data( self::META_LATE, $link_id );
			$note = __( 'Cuenti Pay recibió el pago de este pedido después de que fue cancelado. Revisa el inventario y decide si lo despachas o devuelves el dinero.', 'cuenti-pay' );
			self::hold( $order, 'late_payment', '' !== $transaction ? $note . ' (' . $transaction . ')' : $note );
			Cuenti_Pay_Logger::error( sprintf( 'Order %d: link %s paid after the order was cancelled, on hold by %s', $order->get_id(), $link_id, $source ) );
			return;
		}
		if ( 'duplicate' === $outcome ) {
			$order->add_meta_data( self::META_DUPLICATE, $link_id, false );
			/* translators: %s: payment link id. */
			self::hold( $order, 'duplicate', sprintf( __( 'Cuenti Pay recibió un pago de otro link de este pedido (%s). Revisa si debes devolverlo.', 'cuenti-pay' ), $link_id ) );
			Cuenti_Pay_Logger::error( sprintf( 'Order %d: extra paid link %s, on hold by %s', $order->get_id(), $link_id, $source ) );
			return;
		}

		if ( Cuenti_Pay_Status::ON_HOLD === $decision['action'] ) {
			if ( $order->has_status( 'on-hold' ) && (string) $order->get_meta( self::META_HOLD ) === $decision['reason'] ) {
				return;
			}
			self::record_method( $order, $decision );
			self::hold( $order, $decision['reason'], self::note_for( $decision['reason'], $transaction ) );
			Cuenti_Pay_Logger::debug( sprintf( 'Order %d on_hold (%s) by %s', $order->get_id(), $decision['reason'], $source ) );
			return;
		}

		$order->delete_meta_data( self::META_HOLD );
		$order->update_meta_data( self::META_PAID_LINK, $link_id );
		$label = self::record_method( $order, $decision );
		if ( null !== $label ) {
			/* translators: 1: payment method (Yappy, Tarjeta…), 2: Cuenti transaction id. */
			$order->add_order_note( sprintf( __( 'Pago confirmado por Cuenti Pay con %1$s (%2$s).', 'cuenti-pay' ), $label, $transaction ) );
		} else {
			/* translators: %s: Cuenti transaction id. */
			$order->add_order_note( sprintf( __( 'Pago confirmado por Cuenti Pay (%s).', 'cuenti-pay' ), $transaction ) );
		}
		$order->payment_complete( $transaction ); // Saves the order (meta included).
		Cuenti_Pay_Logger::debug( sprintf( 'Order %d complete by %s (link %s)', $order->get_id(), $source, $link_id ) );

		if ( '' !== $current && $current !== $link_id ) {
			// Paid through a replaced link: the current one must not be paid too (best effort).
			$connection = Cuenti_Pay_Connection::get();
			if ( null !== $connection ) {
				$cancel = Cuenti_Pay_Api::cancel_link( $connection, $current );
				Cuenti_Pay_Logger::debug( sprintf( 'Order %d current link %s cancel: %d', $order->get_id(), $current, $cancel['status'] ) );
			}
		}
	}

	/** On hold with the plugin's reason flag (the cron skips orders the plugin put on hold). */
	/**
	 * 1.3.4 (owner 2026-11-26): the method that paid becomes the order's payment method title («Cuenti Pay · Yappy») and two meta values
	 * the ERP can read (`_cuenti_pay_method` = YAPPY / CARD / CLAVE…, `_cuenti_pay_method_label`). Nothing known = nothing changed.
	 * The caller saves the order.
	 *
	 * @return string|null The label (or code) recorded.
	 */
	private static function record_method( WC_Order $order, array $decision ) {
		$method = isset( $decision['method'] ) && is_array( $decision['method'] ) ? $decision['method'] : array();
		$target = Cuenti_Pay_Methods::for_paid( $method );
		if ( null === $target['title'] ) {
			return null;
		}
		// 1.3.5: Yappy, Tarjeta and Clave move the order to their own payment method (the ERP maps each one to its bank).
		if ( null !== $target['id'] ) {
			$order->set_payment_method( $target['id'] );
		}
		$order->set_payment_method_title( $target['title'] );
		if ( ! empty( $method['code'] ) ) {
			$order->update_meta_data( self::META_METHOD, $method['code'] );
		}
		if ( ! empty( $method['label'] ) ) {
			$order->update_meta_data( self::META_METHOD_LABEL, $method['label'] );
		}
		return ! empty( $method['label'] ) ? $method['label'] : $method['code'];
	}

	private static function hold( WC_Order $order, $reason, $note ) {
		$order->update_meta_data( self::META_HOLD, $reason );
		if ( $order->has_status( 'on-hold' ) ) {
			$order->add_order_note( $note );
			$order->save();
		} else {
			$order->update_status( 'on-hold', $note ); // Saves the order (meta included).
		}
	}

	private static function note_for( $reason, $transaction ) {
		switch ( $reason ) {
			case 'test_mode':
				return __( 'Pago de prueba: no se recibió dinero real.', 'cuenti-pay' );
			case 'amount_mismatch':
			case 'currency_mismatch':
				$note = __( 'El valor pagado no coincide con el pedido. Revísalo en Cuenti Pay antes de despachar.', 'cuenti-pay' );
				return '' !== $transaction ? $note . ' (' . $transaction . ')' : $note;
			case 'expired':
				return __( 'El link de pago de Cuenti Pay venció sin pago.', 'cuenti-pay' );
			case 'cancelled':
				return __( 'El link de pago de Cuenti Pay fue anulado.', 'cuenti-pay' );
		}
		return '';
	}

	/** add_option() fails when the row exists: an atomic lock without extra tables. Stale locks (> 60 s) are taken over. */
	private static function acquire( $lock ) {
		if ( add_option( $lock, time(), '', 'no' ) ) {
			return true;
		}
		$since = (int) get_option( $lock, 0 );
		if ( $since > 0 && time() - $since > 60 ) {
			delete_option( $lock );
			return add_option( $lock, time(), '', 'no' );
		}
		return false;
	}

	/** Thank-you page: one status read (at most every 10 s per order). Never pays from the return itself. */
	public static function before_thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! Cuenti_Pay_Methods::is_cuenti_pay( $order->get_payment_method() ) || ! $order->has_status( 'pending' ) ) {
			return;
		}
		$throttle = 'cuenti_pay_check_' . $order->get_id();
		if ( false !== get_transient( $throttle ) ) {
			return;
		}
		set_transient( $throttle, 1, self::THANKYOU_INTERVAL );
		self::reconcile( $order, 'thankyou' );
	}

	public static function thankyou_message( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! $order->has_status( 'pending' ) ) {
			return;
		}
		echo '<p class="cuenti-pay-pending">' . esc_html__( 'Estamos esperando la confirmación de tu pago. Si ya pagaste, puede tardar unos minutos.', 'cuenti-pay' ) . '</p>';
		$url = (string) $order->get_meta( self::META_LINK_URL );
		if ( self::is_payer_url( $url ) ) {
			echo '<p><a class="button" href="' . esc_url( $url ) . '" rel="noopener noreferrer">' . esc_html__( 'Ir a pagar', 'cuenti-pay' ) . '</a></p>';
		}
	}
}
