<?php
/**
 * WP-Cron reconciler (design §4.4): every 5 minutes, reads the current link of Cuenti Pay orders whose LINK was created
 * in the last 26 hours (a link lives at most 24 h; an order paid days after it was created has a fresh link):
 * `pending` orders, `on-hold` ones the plugin did not put on hold itself (amount mismatch, test payment, duplicate or late
 * payment are left to a person), and then, with what is left of the run, `cancelled` orders that hold a link which never
 * paid them (a payment approved after the cancellation puts the order on hold instead of being lost; a link still payable
 * is cancelled). At most 50 reads per run. It is the fallback when a webhook is lost and the only way a sandbox payment
 * is seen.
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Cron {

	const SCHEDULE = 'cuenti_pay_five_minutes';
	const MAX      = 50;

	public static function init() {
		add_action( CUENTI_PAY_CRON_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function add_schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Cada 5 minutos (Cuenti Pay)', 'cuenti-pay' ),
		);
		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( CUENTI_PAY_CRON_HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, self::SCHEDULE, CUENTI_PAY_CRON_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( CUENTI_PAY_CRON_HOOK );
	}

	public static function run() {
		if ( ! Cuenti_Pay_Connection::is_connected() || ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$now    = time();
		$counts = array();
		$reads  = 0;
		// Open orders first (as before); cancelled ones get what is left of the run, most recently touched first.
		$passes = array(
			array( 'status' => array( 'pending', 'on-hold' ), 'orderby' => 'date', 'order' => 'ASC' ),
			array( 'status' => array( 'cancelled' ), 'orderby' => 'modified', 'order' => 'DESC' ),
		);
		foreach ( $passes as $pass ) {
			if ( $reads >= self::MAX ) {
				break;
			}
			// A link is created with a save of its order, so "modified inside the window" contains every link of the window.
			$orders = wc_get_orders(
				array(
					'limit'          => self::MAX,
					'type'           => 'shop_order',
					'status'         => $pass['status'],
					'payment_method' => Cuenti_Pay_Methods::all_ids(), // 1.3.5: also the paid orders moved to an own method.
					'date_modified'  => '>' . ( $now - Cuenti_Pay_Status::RECONCILE_WINDOW ),
					'orderby'        => $pass['orderby'],
					'order'          => $pass['order'],
					'return'         => 'objects',
				)
			);
			foreach ( $orders as $order ) {
				if ( $reads >= self::MAX ) {
					break;
				}
				if ( ! $order instanceof WC_Order || ! Cuenti_Pay_Status::cron_should_read(
					$order->get_status(),
					(string) $order->get_meta( Cuenti_Pay_Orders::META_HOLD ),
					(string) $order->get_meta( Cuenti_Pay_Orders::META_LINK_ID ),
					(string) $order->get_meta( Cuenti_Pay_Orders::META_CREATED_AT ),
					(string) $order->get_meta( Cuenti_Pay_Orders::META_PAID_LINK ),
					$now
				) ) {
					continue;
				}
				++$reads;
				$action            = Cuenti_Pay_Orders::reconcile( $order, 'cron' );
				$counts[ $action ] = isset( $counts[ $action ] ) ? $counts[ $action ] + 1 : 1;
			}
		}
		if ( $counts ) {
			Cuenti_Pay_Logger::debug( 'Reconcile run: ' . wp_json_encode( $counts ) );
		}
	}
}
