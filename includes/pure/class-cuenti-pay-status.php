<?php
/**
 * Link status -> order action (pure: no WordPress calls). Design §6.2, §6.5: an order is decided ONLY from the answer of
 * `GET /store/checkout-links/:id`; the thin webhook gives the link id and nothing else.
 *
 * Actions: 'complete' (payment_complete), 'on_hold' (money to check by a person), 'cancel' (link ended unpaid),
 * 'wait' (nothing yet), 'ignore' (event that is not for an order).
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Status {

	const COMPLETE = 'complete';
	const ON_HOLD  = 'on_hold';
	const CANCEL   = 'cancel';
	const WAIT     = 'wait';
	const IGNORE   = 'ignore';

	/** WP-Cron reads orders whose LINK was created in the last 26 hours (a link lives at most 24 hours). */
	const RECONCILE_WINDOW = 93600;

	/** Hold reasons the plugin sets itself (order meta `_cuenti_pay_hold`): the cron leaves those orders alone. */
	const HOLD_REASONS = array( 'amount_mismatch', 'currency_mismatch', 'test_mode', 'duplicate', 'late_payment' );

	/**
	 * Decision from `GET /store/checkout-links/{id}`:
	 * `{id, status, amount, currency, reference, expires_at, paid: {at, test_mode, transaction_id} | null, in_progress}`.
	 *
	 * A link that ended (`expired`, `cancelled`) while a payment is still in progress (`in_progress: true`) is not a final
	 * answer: the order waits and the cron reads again, because the payment may be approved seconds later.
	 *
	 * @param array  $link           Link answer.
	 * @param string $order_amount   Order total as a decimal string.
	 * @param string $order_currency Order currency.
	 * @return array{action: string, reason: string, transaction_id: string|null, method: array{code: string|null, label: string|null}}
	 */
	public static function from_link( array $link, $order_amount, $order_currency ) {
		$status = isset( $link['status'] ) && is_string( $link['status'] ) ? $link['status'] : '';
		if ( 'expired' === $status || 'cancelled' === $status ) {
			return self::in_progress( $link ) ? self::decision( self::WAIT, 'in_progress' ) : self::decision( self::CANCEL, $status );
		}
		$paid = isset( $link['paid'] ) && is_array( $link['paid'] ) ? $link['paid'] : null;
		if ( 'paid' !== $status || null === $paid ) {
			// A `paid` status without its `paid` block is half an answer: wait for the next read, never complete.
			return self::decision( self::WAIT, 'active' === $status || 'paused' === $status ? 'pending' : 'unknown' );
		}
		$method = self::paid_method( $link );
		if ( ! empty( $paid['test_mode'] ) ) {
			return self::decision( self::ON_HOLD, 'test_mode', null, $method );
		}
		$transaction = isset( $paid['transaction_id'] ) && is_string( $paid['transaction_id'] ) && '' !== $paid['transaction_id']
			? $paid['transaction_id']
			: ( isset( $link['id'] ) && is_string( $link['id'] ) ? $link['id'] : null );
		$mismatch    = self::mismatch(
			isset( $link['amount'] ) ? $link['amount'] : null,
			isset( $link['currency'] ) ? $link['currency'] : null,
			$order_amount,
			$order_currency
		);
		if ( null !== $mismatch ) {
			return self::decision( self::ON_HOLD, $mismatch, $transaction, $method );
		}
		return self::decision( self::COMPLETE, 'paid', $transaction, $method );
	}

	/** Link id of a thin `payment.accepted` event (`data.link_id`), null for anything else. */
	public static function webhook_link_id( array $event ) {
		if ( ! isset( $event['type'] ) || 'payment.accepted' !== $event['type'] ) {
			return null;
		}
		if ( ! isset( $event['data'] ) || ! is_array( $event['data'] ) || ! isset( $event['data']['link_id'] ) ) {
			return null;
		}
		$link_id = $event['data']['link_id'];
		return is_string( $link_id ) && preg_match( '/^lnk_[A-Za-z0-9]{4,64}$/', $link_id ) ? $link_id : null;
	}

	/**
	 * What to do with an order's previous link before paying again (M1), from `GET /store/checkout-links/{id}`:
	 * 'reuse' (active, same amount and currency), 'settle' (paid: apply it, no new link), 'cancel' (active with another
	 * amount or paused: cancel it, then create), 'create' (ended, or 404 for a link of the CURRENT connection),
	 * 'other_connection' (404 for a link another connection created: it cannot be read with this key and may be paid, so
	 * no new link), 'unknown' (anything else, or a payment in progress on a link that would be replaced: no new link while
	 * the previous one might be paid).
	 *
	 * @param int        $http            HTTP status of the read (0 = network failure).
	 * @param array|null $link            Decoded answer.
	 * @param string     $link_id         The link that was read.
	 * @param bool       $same_connection Whether the order's link was created by the current connection (`connection_matches`).
	 */
	public static function previous_link_step( $http, $link, $link_id, $order_amount, $order_currency, $same_connection = true ) {
		if ( 404 === $http ) {
			return $same_connection ? 'create' : 'other_connection';
		}
		if ( 200 !== $http || ! is_array( $link ) || ! isset( $link['id'], $link['status'] ) || $link['id'] !== $link_id ) {
			return 'unknown';
		}
		switch ( $link['status'] ) {
			case 'paid':
				return isset( $link['paid'] ) && is_array( $link['paid'] ) ? 'settle' : 'unknown';
			case 'expired':
			case 'cancelled':
				return self::in_progress( $link ) ? 'unknown' : 'create';
			case 'paused':
				return self::in_progress( $link ) ? 'unknown' : 'cancel';
			case 'active':
				$same = isset( $link['currency'], $link['amount'] ) && is_string( $link['currency'] )
					&& strtoupper( $link['currency'] ) === strtoupper( (string) $order_currency )
					&& self::amounts_equal( $link['amount'], (string) $order_amount );
				if ( $same ) {
					return 'reuse';
				}
				// A cancel stops new attempts only: the payment in progress could still be approved next to a new link.
				return self::in_progress( $link ) ? 'unknown' : 'cancel';
		}
		return 'unknown';
	}

	/** Whether the link stored on an order was created by the current connection (both ids known and equal). */
	public static function connection_matches( $stored_connection_id, $current_connection_id ) {
		return is_string( $stored_connection_id ) && '' !== $stored_connection_id && $stored_connection_id === $current_connection_id;
	}

	/** `in_progress: true` of a link answer (only the boolean counts; an answer without the field is not in progress). */
	public static function in_progress( $link ) {
		return is_array( $link ) && isset( $link['in_progress'] ) && true === $link['in_progress'];
	}

	/**
	 * Answer of `POST /store/checkout-links/{id}/cancel` for the link of an order cancelled in WooCommerce:
	 * 'closed' (cancelled or already expired), 'in_progress' (closed, but a payment was in flight: read again later),
	 * 'paid' (the link was paid meanwhile: read it and put the order on hold), 'failed' (anything else).
	 *
	 * @param int         $http    HTTP status (0 = network failure).
	 * @param array|null  $body    Decoded answer.
	 * @param string|null $code    API error code.
	 * @param string      $link_id The link that was cancelled.
	 */
	public static function link_close_outcome( $http, $body, $code, $link_id ) {
		if ( 409 === $http && 'LINK_NOT_CANCELLABLE' === $code ) {
			return 'paid';
		}
		if ( 200 !== $http || ! is_array( $body ) || ! isset( $body['id'], $body['status'] ) || $body['id'] !== $link_id ) {
			return 'failed';
		}
		if ( 'paid' === $body['status'] ) {
			return 'paid';
		}
		if ( 'cancelled' === $body['status'] || 'expired' === $body['status'] ) {
			return self::in_progress( $body ) ? 'in_progress' : 'closed';
		}
		return 'failed';
	}

	/** A cancelled order must not keep a payable link: true when its link still reads active or paused. */
	public static function should_close_link( $order_status, $link ) {
		if ( 'cancelled' !== $order_status || ! is_array( $link ) || ! isset( $link['status'] ) ) {
			return false;
		}
		return 'active' === $link['status'] || 'paused' === $link['status'];
	}

	/**
	 * A paid link (complete or on-hold decision) against the order's state (M1.3): 'apply' (order still open),
	 * 'noop' (this same link already paid it), 'duplicate' (paid by another link: on-hold for a person), 'late_payment'
	 * (a cancelled order paid through its own current link: the payment arrived after the cancellation; on-hold for a
	 * person with its own note).
	 *
	 * @param string $order_state 'open' | 'paid' | 'cancelled'.
	 * @param string $paid_by     Link that completed the order (meta `_cuenti_pay_paid_link`), '' when unknown.
	 * @param string $order_tx    Order transaction id.
	 * @param string $current     Current link of the order.
	 * @param string $link_id     Link that reads paid.
	 * @param string $tx          Its transaction id.
	 */
	public static function paid_link_outcome( $order_state, $paid_by, $order_tx, $current, $link_id, $tx ) {
		if ( 'open' === $order_state ) {
			return 'apply';
		}
		if ( 'paid' === $order_state ) {
			if ( '' !== (string) $paid_by ) {
				return $paid_by === $link_id ? 'noop' : 'duplicate';
			}
			// Orders paid before `_cuenti_pay_paid_link` existed: same transaction or the current link = the same payment.
			if ( ( '' !== (string) $order_tx && $order_tx === $tx ) || $current === $link_id ) {
				return 'noop';
			}
		}
		if ( 'cancelled' === $order_state && '' === (string) $paid_by && '' !== (string) $link_id && $current === $link_id ) {
			return 'late_payment';
		}
		return 'duplicate';
	}

	/** WP-Cron filter (L6): pending orders, and on-hold ones the plugin did not put on hold itself. */
	public static function should_reconcile( $status, $hold_reason ) {
		if ( 'pending' === $status ) {
			return true;
		}
		return 'on-hold' === $status && ! in_array( (string) $hold_reason, self::HOLD_REASONS, true );
	}

	/**
	 * WP-Cron scope of one order (W9, W3): its link was created inside the window (an order paid days after it was created
	 * has a fresh link), and the order is pending, on hold for a reason that is not ours, or CANCELLED while it holds a link
	 * that never paid it (a payment approved after the cancellation is surfaced instead of lost).
	 *
	 * @param string $status          Order status without the `wc-` prefix.
	 * @param string $hold_reason     Meta `_cuenti_pay_hold`.
	 * @param string $link_id         Current link of the order.
	 * @param string $link_created_at Meta `_cuenti_pay_link_created_at` (ISO 8601); unknown or unreadable = inside the window.
	 * @param string $paid_link       Meta `_cuenti_pay_paid_link`.
	 * @param int    $now             Unix time.
	 */
	public static function cron_should_read( $status, $hold_reason, $link_id, $link_created_at, $paid_link, $now ) {
		if ( '' === (string) $link_id ) {
			return false;
		}
		$created = is_string( $link_created_at ) && '' !== $link_created_at ? strtotime( $link_created_at ) : false;
		if ( false !== $created && (int) $now - $created > self::RECONCILE_WINDOW ) {
			return false;
		}
		if ( 'cancelled' === $status ) {
			return '' === (string) $paid_link;
		}
		return self::should_reconcile( $status, $hold_reason );
	}

	/** Same amount in cents (decimal strings with at most 2 decimals). */
	public static function amounts_equal( $a, $b ) {
		$left  = Cuenti_Pay_Payload::minor_units( is_string( $a ) ? $a : null );
		$right = Cuenti_Pay_Payload::minor_units( is_string( $b ) ? $b : null );
		return null !== $left && $left === $right;
	}

	/** 'currency_mismatch' | 'amount_mismatch' | null. */
	private static function mismatch( $paid_amount, $paid_currency, $order_amount, $order_currency ) {
		if ( ! is_string( $paid_currency ) || strtoupper( $paid_currency ) !== strtoupper( (string) $order_currency ) ) {
			return 'currency_mismatch';
		}
		if ( ! self::amounts_equal( $paid_amount, (string) $order_amount ) ) {
			return 'amount_mismatch';
		}
		return null;
	}

	/**
	 * 1.3.4 (owner 2026-11-26): the method that paid the link (`paid.method`, `paid.method_label` of the link answer), for the order and
	 * the ERP. A code outside `A-Z0-9_` (2..32) or a label that is not one short line is dropped: never invented, never stored raw.
	 *
	 * @param array $link Link answer.
	 * @return array{code: string|null, label: string|null}
	 */
	public static function paid_method( array $link ) {
		$paid  = isset( $link['paid'] ) && is_array( $link['paid'] ) ? $link['paid'] : array();
		$code  = isset( $paid['method'] ) && is_string( $paid['method'] ) && preg_match( '/^[A-Z0-9_]{2,32}$/', $paid['method'] ) ? $paid['method'] : null;
		$label = isset( $paid['method_label'] ) && is_string( $paid['method_label'] ) ? trim( $paid['method_label'] ) : '';
		if ( '' === $label || preg_match( '/[\x00-\x1F<>]/', $label ) || ( function_exists( 'mb_strlen' ) ? mb_strlen( $label ) : strlen( $label ) ) > 40 ) {
			$label = null;
		}
		return array( 'code' => $code, 'label' => $label );
	}

	/** «Cuenti Pay · Yappy» (the label, else the code); null when nothing is known, so the order keeps its title. */
	public static function method_title( array $method ) {
		$name = isset( $method['label'] ) && is_string( $method['label'] ) && '' !== $method['label']
			? $method['label']
			: ( isset( $method['code'] ) && is_string( $method['code'] ) && '' !== $method['code'] ? $method['code'] : null );
		return null === $name ? null : 'Cuenti Pay · ' . $name;
	}

	private static function decision( $action, $reason, $transaction_id = null, $method = null ) {
		return array(
			'action'         => $action,
			'reason'         => $reason,
			'transaction_id' => $transaction_id,
			'method'         => is_array( $method ) ? $method : array( 'code' => null, 'label' => null ),
		);
	}
}
