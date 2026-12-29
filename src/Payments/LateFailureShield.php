<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Stops a late Razorpay "payment.failed" webhook from undoing a settled payment.
 *
 * The defect. The Razorpay addon's handlePaymentFailed() locates the FluentCart
 * transaction (by Razorpay payment id, else by the transaction hash that
 * Razorpay copies from the order notes onto EVERY attempt) and sets it to
 * failed without looking at its current status. One Razorpay order can carry
 * several attempts: the customer's card is declined, they retry with UPI and
 * pay. Razorpay does not promise webhook ordering, so the first attempt's
 * "failed" can arrive after the second attempt's "captured". Both resolve to the
 * same transaction, so a paid transaction is rewritten to failed and a
 * payment-failed event is dispatched for an order that has in fact been paid.
 *
 * The seam. The addon hangs its handler on
 * `fluent_cart/payments/razorpay/webhook_payment_failed` at priority 10 and
 * ends the request itself. This runs earlier (priority 5). When the located
 * transaction is already settled, it acknowledges the webhook with HTTP 200 —
 * so Razorpay stops retrying — and ends the request before the addon's handler
 * runs. In every other case it returns and the addon behaves exactly as it
 * does today. Nothing in the addon is edited, so a plugin update cannot
 * silently remove the protection; if an update renames the hook the shield
 * simply never fires, which is the pre-existing behaviour, not a new failure.
 *
 * Only a status that proves money (or a held authorisation) is protected. A
 * pending or already-failed transaction still takes the failure, so genuine
 * declines are recorded exactly as before.
 */
final class LateFailureShield {

	const HOOK     = 'fluent_cart/payments/razorpay/webhook_payment_failed';
	const PRIORITY = 5; // the addon registers at 10

	/** Statuses a stale "failed" must never overwrite. */
	const PROTECTED = array( 'succeeded', 'authorized', 'refunded', 'partially_refunded' );

	/** @var callable|null Test seam: fn(array $payment): ?object transaction. */
	public static $finder = null;

	/** @var callable|null Test seam: fn(int $code, string $message): void. Default responds and exits. */
	public static $responder = null;

	public static function register(): void {
		add_action( self::HOOK, array( __CLASS__, 'shield' ), self::PRIORITY, 1 );
	}

	/**
	 * @param mixed $data The addon's payload: array{payload, order, event}.
	 */
	public static function shield( $data ): void {
		try {
			$payment = is_array( $data ) && isset( $data['payload']['payment']['entity'] ) && is_array( $data['payload']['payment']['entity'] )
				? $data['payload']['payment']['entity']
				: array();
			if ( empty( $payment['id'] ) ) {
				return; // let the addon produce its own 400
			}

			$transaction = self::find_transaction( $payment );
			if ( ! $transaction || ! self::is_protected( (string) ( $transaction->status ?? '' ) ) ) {
				return;
			}

			self::log( $transaction, (string) $payment['id'] );
			self::respond( 200, 'Ignored: transaction already settled' );
		} catch ( \Throwable $e ) {
			// Never let the shield itself break webhook handling: fall through to the addon.
			return;
		}
	}

	/** True when a stale failure must not overwrite this status. */
	public static function is_protected( string $status ): bool {
		return in_array( $status, self::PROTECTED, true );
	}

	/** Same lookup order as the addon: payment id first, then the transaction hash in the notes. */
	private static function find_transaction( array $payment ) {
		if ( is_callable( self::$finder ) ) {
			return call_user_func( self::$finder, $payment );
		}
		$model = '\\FluentCart\\App\\Models\\OrderTransaction';
		if ( ! class_exists( $model ) ) {
			return null;
		}

		$tx = $model::query()
			->where( 'vendor_charge_id', (string) $payment['id'] )
			->where( 'payment_method', 'razorpay' )
			->first();
		if ( $tx ) {
			return $tx;
		}

		$hash = isset( $payment['notes']['transaction_hash'] ) ? (string) $payment['notes']['transaction_hash'] : '';
		if ( '' === $hash ) {
			return null;
		}
		return $model::query()
			->where( 'uuid', $hash )
			->where( 'payment_method', 'razorpay' )
			->first();
	}

	private static function log( $transaction, string $payment_id ): void {
		if ( ! function_exists( 'fluent_cart_add_log' ) ) {
			return;
		}
		fluent_cart_add_log(
			'Late Razorpay failure ignored',
			sprintf( 'Razorpay reported payment %s failed after this transaction was already %s. The earlier attempt was a retry; the payment stands.', $payment_id, (string) $transaction->status ),
			'info',
			array(
				'module_name' => 'order',
				'module_id'   => (int) ( $transaction->order_id ?? 0 ),
			)
		);
	}

	private static function respond( int $code, string $message ): void {
		if ( is_callable( self::$responder ) ) {
			call_user_func( self::$responder, $code, $message );
			return;
		}
		http_response_code( $code );
		echo wp_json_encode( array( 'message' => $message, 'status' => 'success' ) );
		exit;
	}
}
