<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Thin HVACB write: records an offline part payment that FluentCart free has no
 * route for. Written against FluentCart 2.2.0 internals; every class and call
 * here is verified in the G2 staging run before it is relied on.
 */
final class PaymentWriter {
	/**
	 * @throws OrderException
	 */
	public function record( $order_id, $amount_minor, $method, $reference ) {
		$amount_minor = (int) $amount_minor;
		if ( $amount_minor < 1 ) {
			throw new OrderException( 'invalid_amount', 'Payment amount must be positive.' );
		}
		$order_cls = '\\FluentCart\\App\\Models\\Order';
		$tx_cls    = '\\FluentCart\\App\\Models\\OrderTransaction';
		if ( ! class_exists( $order_cls ) || ! class_exists( $tx_cls ) ) {
			throw new OrderException( 'fluentcart_missing', 'The store is not available.' );
		}
		$order = $order_cls::query()->find( (int) $order_id );
		if ( ! $order ) {
			throw new OrderException( 'order_not_found', 'Order not found.' );
		}
		$vendor = 'hvacb-' . sanitize_key( (string) $reference );
		$dupe = $tx_cls::query()->where( 'order_id', $order->id )->where( 'vendor_charge_id', $vendor )->first();
		if ( $dupe ) {
			// A previous attempt may have recorded the transaction before status sync failed.
			// Reconcile through FluentCart's native instance helper without charging again.
			self::sync_native( $order, $dupe );
			return (int) $dupe->id;
		}
		if ( (string) $order->status === \FluentCart\App\Helpers\Status::ORDER_CANCELED ) {
			throw new OrderException( 'cancelled_order', 'Cannot record payment on a canceled order.' );
		}
		$due = (int) $order->total_amount - (int) $order->total_paid;
		if ( $amount_minor > $due ) {
			throw new OrderException( 'overpayment', 'Payment is more than the balance due.' );
		}
		// FluentCart calculates the billed subscription cycles from SUCCESSFUL
		// transactions with subscription_id. Without this linkage, renewals can
		// collect money without advancing the native bill count/end-of-term.
		$subscription_id = 0;
		$sub_cls = '\\FluentCart\\App\\Models\\Subscription';
		if ( class_exists( $sub_cls ) ) {
			$parent = 'renewal' === (string) $order->type ? (int) $order->parent_id : (int) $order->id;
			$sub = $parent > 0 ? $sub_cls::query()->where( 'parent_order_id', $parent )->first() : null;
			if ( $sub ) {
				$subscription_id = (int) $sub->id;
				// The vendor counts EACH successful subscription charge as one
				// billing cycle. Do not let two instalments count as two renewals.
				// Subscription purchase/renewal payments must be settled in full.
				$previous_charges = (int) $tx_cls::query()->where( 'order_id', $order->id )
					->where( 'subscription_id', $subscription_id )->where( 'transaction_type', 'charge' )
					->whereIn( 'status', \FluentCart\App\Helpers\Status::getTransactionSuccessStatuses() )->count();
				if ( $amount_minor !== $due || $previous_charges > 0 ) {
					throw new OrderException( 'subscription_full_payment_required', 'A recurring billing cycle needs one fully settled payment. Review partial or previous receipts in Orders before proceeding.' );
				}
			}
		}
		// Checkout leaves a pending "pay later" charge for the full amount. When that exact amount is now
		// received, settle that row instead of adding a second charge that the receipt would list twice.
		$tx = null;
		if ( ! $subscription_id ) {
			$pending = $tx_cls::query()->where( 'order_id', $order->id )->where( 'transaction_type', 'charge' )
				->where( 'status', 'pending' )->where( 'payment_method', 'offline_payment' )->where( 'total', $amount_minor )->orderBy( 'id' )->first();
			if ( $pending && '' === (string) $pending->vendor_charge_id ) {
				$pending->payment_method      = sanitize_key( (string) $method );
				$pending->payment_method_type = sanitize_key( (string) $method );
				$pending->status              = 'succeeded';
				$pending->vendor_charge_id    = $vendor;
				$pending->save();
				$tx = $pending;
			}
		}
		if ( ! $tx ) {
		$tx = $tx_cls::query()->create( array(
			'order_id'         => $order->id,
			'subscription_id'  => $subscription_id ?: null,
			'order_type'       => (string) $order->type,
			'transaction_type' => 'charge',
			'payment_method'   => sanitize_key( (string) $method ),
			'payment_method_type' => sanitize_key( (string) $method ),
			'payment_mode'     => (string) $order->mode,
			'status'           => 'succeeded',
			'total'            => $amount_minor,
			'vendor_charge_id' => $vendor,
			'currency'         => $order->currency,
		) );
		}
		// FluentCart 2.2.0 exposes these as INSTANCE methods. syncOrderStatuses()
		// derives the paid balance from transactions and dispatches paid hooks once.
		self::sync_native( $order, $tx );
		self::retitle( (int) $order->id );
		return (int) $tx->id;
	}

	/** Plain names for the ways HVACB records money. Anything else keeps the store's own name. */
	const LABELS = array( 'upi_manual' => 'UPI', 'offline_payment' => 'Cash', 'bank_transfer' => 'Bank transfer', 'other' => 'Other' );

	/**
	 * FluentCart's admin order screen stamps every order created for a booking "Bank Transfer", whatever the customer pays by.
	 * Put the real method(s) in that label once money is recorded, so the order header matches the payment rows.
	 * Display text only: the order's payment_method column is left alone.
	 */
	public static function retitle( int $order_id ): void {
		try {
			$order_cls = '\\FluentCart\\App\\Models\\Order';
			$tx_cls    = '\\FluentCart\\App\\Models\\OrderTransaction';
			if ( ! class_exists( $order_cls ) || ! class_exists( $tx_cls ) ) { return; }
			$order = $order_cls::query()->find( $order_id );
			if ( ! $order || 'offline_payment' !== (string) $order->payment_method ) { return; }
			$rows = $tx_cls::query()->where( 'order_id', $order_id )->where( 'transaction_type', 'charge' )->where( 'status', 'succeeded' )->orderBy( 'id' )->get();
			$names = array();
			foreach ( $rows as $r ) {
				$m = (string) $r->payment_method;
				$names[ $m ] = self::LABELS[ $m ] ?? ucwords( str_replace( '_', ' ', $m ) );
			}
			if ( ! $names ) { return; }
			$title = implode( ' + ', array_values( $names ) );
			if ( $title !== (string) $order->payment_method_title ) {
				$order->payment_method_title = $title;
				$order->save();
			}
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] Could not update the order payment label: ' . $e->getMessage() );
		}
	}

	/**
	 * FluentCart 2.2.0 syncOrderStatuses() recalculates transaction totals, but
	 * keeps the previous status for a partial, non-refunded payment. Explicitly
	 * mark that partial state first; the native helper then remains the owner of
	 * final totals and paid/refunded transitions and dispatches the paid event once.
	 *
	 * This also repairs a previously inserted transaction on an idempotent retry.
	 */
	private static function sync_native( $order, $transaction ): void {
		$paid = (int) \FluentCart\App\Models\OrderTransaction::query()
			->where( 'order_id', $order->id )
			->whereIn( 'status', \FluentCart\App\Helpers\Status::getTransactionSuccessStatuses() )
			->sum( 'total' );
		if ( $paid > 0 && $paid < (int) $order->total_amount ) {
			$order->payment_status = \FluentCart\App\Helpers\Status::PAYMENT_PARTIALLY_PAID;
			$order->save();
		}
		( new \FluentCart\App\Helpers\StatusHelper( $order ) )->syncOrderStatuses( $transaction );
	}
}
