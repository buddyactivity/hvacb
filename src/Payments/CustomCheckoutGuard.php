<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Stops FluentCart's existing-order checkout from collecting money against an
 * order that is already part paid.
 *
 * Why this exists. Two defects in the installed FluentCart 2.2.0 combine badly
 * on a part-paid order:
 *
 *   1. CustomCheckout::handleCustomCheckoutRedirect() computes
 *      `$order->total_amount - $order->paid`. There is no `paid` column,
 *      fillable or accessor on the Order model, so the expression is
 *      `total_amount - null` and the "no due amount" guard never fires. A
 *      part-paid order is admitted, and `partially_paid` is not excluded by
 *      the payment-status check above it.
 *
 *   2. CheckoutProcessor::getAdjustedOrder() then prepares the charge as
 *      `total => order.total_amount` — the FULL order total, not the balance —
 *      and picks the transaction to reuse with `->first()`, with no status
 *      filter and no ORDER BY.
 *
 * So a customer with a 2,000 advance against a 10,000 order would be charged
 * 10,000, and whichever transaction row happens to come back first may be
 * refilled. Today the succeeded receipt is shielded only incidentally, because
 * OrderAdapter always plants a pending offline_payment transaction first; that
 * is luck, not a guarantee, and `first()` has no deterministic order anyway.
 *
 * There is no vendor seam to correct the amount from here: the only filter in
 * that path, `fluent_cart/checkout/order_data`, filters ORDER data and runs
 * before the transaction is built, so the charge total cannot be adjusted.
 * Refusing entry is therefore the only safe option that does not patch vendor
 * files, and it is what makes "HVACB does not do partial payments online"
 * actually true rather than merely unadvertised — FluentCart's own customer
 * portal hands out this link independently of HVACB, from
 * CustomerOrderController::getCustomPaymentLink(), and the checkout URL needs
 * only the order hash, with no login at all.
 *
 * Scope. By default this guards EVERY part-paid order, not only bookings,
 * because the overcharge is FluentCart's and applies to any order. A store
 * that genuinely wants the vendor behaviour for its non-booking orders can
 * narrow it:
 *
 *     add_filter( 'hvacb_guard_custom_checkout', function ( $guard, $order ) {
 *         return (bool) ( new \HVACB\Commerce\OrderLinkStore() )->by_order_id( $order->id );
 *     }, 10, 2 );
 *
 * Remove this guard only once the vendor charges the true balance and leaves
 * succeeded transactions untouched. It is deliberately independent of
 * OnlinePaymentFlags: turning a flag on must not be able to open this door.
 */
final class CustomCheckoutGuard {

	/**
	 * FluentCart's own handler is attached at priority 10, so priority 1 runs
	 * first and can stop the request before a cart is built or a redirect sent.
	 */
	public static function register(): void {
		add_action( 'fluent_cart_action_custom_checkout', array( __CLASS__, 'guard' ), 1, 1 );
	}

	/**
	 * @param mixed $data The action payload; carries order_hash.
	 */
	public static function guard( $data ): void {
		$order = self::resolve_order( $data );
		if ( ! $order ) {
			// Let FluentCart handle an unknown hash and report it its own way.
			return;
		}

		// A pay-now booking whose held time has run out cannot be paid through this link
		// any more: the time was released and may already belong to someone else.
		if ( self::is_released_hold( $order ) ) {
			self::refuse_released();
		}

		if ( ! self::is_part_paid( $order ) ) {
			return;
		}

		/**
		 * Whether to refuse this part-paid order's online checkout.
		 *
		 * @param bool   $guard True to refuse.
		 * @param object $order The FluentCart order model.
		 */
		if ( ! apply_filters( 'hvacb_guard_custom_checkout', true, $order ) ) {
			return;
		}

		self::log( $order );
		self::refuse( $order );
	}

	/** The order behind this request, or null. */
	private static function resolve_order( $data ) {
		$hash = '';
		if ( is_array( $data ) ) {
			$hash = (string) ( $data['order_hash'] ?? '' );
		} elseif ( is_string( $data ) ) {
			$hash = $data;
		}
		$hash = sanitize_text_field( $hash );
		if ( '' === $hash ) {
			return null;
		}

		$class = '\\FluentCart\\App\\Models\\Order';
		if ( ! class_exists( $class ) ) {
			return null;
		}
		try {
			return $class::query()->where( 'uuid', $hash )->first() ?: null;
		} catch ( \Throwable $e ) {
			// Cannot establish the order's paid state, so cannot clear it to pay.
			return null;
		}
	}

	/**
	 * True when any money has already been recorded against this order.
	 *
	 * Reads the stored total_paid column AND, where available, the live sum of
	 * succeeded transactions, because a column that has not been recounted yet
	 * would otherwise let a part-paid order through. Either being positive is
	 * enough to refuse.
	 */
	private static function is_part_paid( $order ): bool {
		if ( (int) ( $order->total_paid ?? 0 ) > 0 ) {
			return true;
		}
		if ( (int) ( $order->total_refund ?? 0 ) > 0 ) {
			return true;
		}
		if ( in_array( (string) ( $order->payment_status ?? '' ), array( 'partially_paid', 'partially_refunded', 'refunded' ), true ) ) {
			return true;
		}
		if ( method_exists( $order, 'getTotalPaidAmount' ) ) {
			try {
				if ( (int) $order->getTotalPaidAmount() > 0 ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				// An unreadable ledger is not proof the order is unpaid.
				return true;
			}
		}
		return false;
	}

	/** True when this order belongs to a pay-now booking that was released unpaid. */
	private static function is_released_hold( $order ): bool {
		try {
			$link = ( new \HVACB\Commerce\OrderLinkStore() )->by_order_id( (int) ( $order->id ?? 0 ) );
			if ( ! $link ) {
				return false;
			}
			$booking = ( new \HVACB\Booking\BookingRepository() )->find( (int) $link['booking_id'] );
			return $booking
				&& 'failed' === (string) $booking['status']
				&& in_array( (string) $booking['crm_last_error'], array( OnlineHold::EXPIRED, OnlineHold::ORDER_CANCELLED ), true );
		} catch ( \Throwable $e ) {
			return false; // unreadable: fall through to the ordinary checks
		}
	}

	private static function refuse_released(): void {
		wp_die(
			wp_kses_post( '<p>' . esc_html__( 'The time held for this payment has run out, so this payment link is no longer valid.', 'hvacb' ) . '</p><p>' . esc_html__( 'Please start your booking again and choose a time.', 'hvacb' ) . '</p>' ),
			esc_html__( 'Payment link expired', 'hvacb' ),
			array( 'response' => 410 )
		);
	}

	private static function log( $order ): void {
		if ( ! function_exists( 'fluent_cart_add_log' ) || ! method_exists( $order, 'addLog' ) ) {
			return;
		}
		try {
			$order->addLog(
				__( 'Online payment refused for a part-paid order', 'hvacb' ),
				__( 'HVACB blocked the store’s existing-order checkout because this order already has a recorded payment, and that checkout would charge the full order total rather than the balance. Collect the balance through the business.', 'hvacb' ),
				'info',
				'HVACB'
			);
		} catch ( \Throwable $e ) {
			return; // never let logging break the refusal
		}
	}

	/** Stop the request with an explanation the customer can act on. */
	private static function refuse( $order ): void {
		$support = '';
		if ( class_exists( '\\HVACB\\Core\\BusinessContext' ) ) {
			try {
				$support = (string) \HVACB\Core\BusinessContext::get()->getPhone();
			} catch ( \Throwable $e ) {
				$support = '';
			}
		}

		$message = '<p>' . esc_html__( 'This order already has a payment recorded against it, so the remaining balance cannot be paid online.', 'hvacb' ) . '</p>';
		$message .= '<p>' . esc_html__( 'Please settle the balance directly with the business, who can confirm the exact amount outstanding.', 'hvacb' ) . '</p>';
		if ( '' !== $support ) {
			$message .= '<p>' . sprintf(
				/* translators: %s: the business phone number. */
				esc_html__( 'You can reach us on %s.', 'hvacb' ),
				'<strong>' . esc_html( $support ) . '</strong>'
			) . '</p>';
		}

		wp_die(
			wp_kses_post( $message ),
			esc_html__( 'Balance cannot be paid online', 'hvacb' ),
			array( 'response' => 409 )
		);
	}
}
