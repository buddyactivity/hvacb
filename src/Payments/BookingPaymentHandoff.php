<?php
namespace HVACB\Payments;

use HVACB\Commerce\OrderLinkStore;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Hands a customer from a booking to FluentCart's checkout for THAT SAME order.
 *
 * This is the only route by which HVACB sends anyone to pay online. It creates
 * no order, no cart and no transaction: it re-reads the native order that
 * OrderAdapter already created, satisfies itself that a full online payment is
 * safe right now, and returns FluentCart's own existing-order link.
 *
 * Everything it decides on is read server-side from the native order. The
 * caller passes a booking it has already authorized and NOTHING else — no
 * order id, no amount, no gateway slug. The booking's own total_minor and
 * paid_minor are deliberately not trusted either; they are a mirror written by
 * OrderReactions and can lag the order.
 *
 * Why it refuses anything that is not fully unpaid: FluentCart 2.2.0's
 * existing-order checkout always charges order.total_amount (see
 * CustomCheckoutGuard for the full reasoning), so the only amount it can
 * collect correctly is the whole total of an order where nothing has been paid.
 * That makes this check and the guard two halves of one rule — the guard stops
 * what this would never have sent. Advance and balance collection stay on the
 * manual UPI and bank rails.
 *
 * Returns the handoff details, or a WP_Error whose code is a reason that
 * PaymentStatePresenter can turn into a sentence.
 */
final class BookingPaymentHandoff {

	/** Order types this phase can collect for. Subscriptions have their own gates. */
	const PAYABLE_TYPES = array( 'payment' );

	/**
	 * @param array                $booking A booking row the caller has already authorized.
	 * @param OrderLinkStore|null  $links   Injectable for tests; the real store by default.
	 * @return array{url:string,order_id:int,order_uuid:string,amount_minor:int,currency:string,gateways:array}|\WP_Error
	 */
	public static function resolve( array $booking, $links = null ) {
		// 1. Owner policy. Enabling a gateway in FluentCart is not consent to
		//    collect at booking; that is this flag's job.
		if ( ! OnlinePaymentFlags::enabled( OnlinePaymentFlags::FULL ) ) {
			return self::refuse( 'online_payment_disabled' );
		}

		// 2. A provider that can actually charge, verified against FluentCart.
		$ready = NativeGatewayAvailability::ready_slugs();
		if ( ! $ready ) {
			return self::refuse( 'gateway_unavailable' );
		}

		// 3. The booking must be live: either a real booking, or a pay-now placeholder
		//    whose held time has not run out. An expired placeholder is refused with
		//    its own reason so the customer is told to start again, not shown a fault.
		$status = (string) ( $booking['status'] ?? '' );
		if ( OnlineHold::STATUS === $status ) {
			$until = (string) ( $booking['payment_hold_expires_at'] ?? '' );
			if ( '' !== $until && $until <= gmdate( 'Y-m-d H:i:s' ) ) {
				return self::refuse( 'hold_expired' );
			}
		} elseif ( 'failed' === $status && OnlineHold::EXPIRED === (string) ( $booking['crm_last_error'] ?? '' ) ) {
			return self::refuse( 'hold_expired' );
		} elseif ( 'success' !== $status ) {
			return self::refuse( 'booking_not_confirmed' );
		}
		if ( ! empty( $booking['is_enquiry'] ) ) {
			return self::refuse( 'booking_is_enquiry' );
		}
		if ( ! empty( $booking['is_test'] ) ) {
			return self::refuse( 'booking_is_test' );
		}

		// 4. The one native order this booking owns.
		$links = $links instanceof OrderLinkStore ? $links : new OrderLinkStore();
		$link  = $links->primary_by_booking_id( (int) ( $booking['id'] ?? 0 ) );
		if ( ! $link ) {
			return self::refuse( 'order_not_linked' );
		}
		if ( ! in_array( (string) $link['state'], array( OrderLinkStore::CREATED, OrderLinkStore::READY ), true ) ) {
			// preparing or needs_attention: a person must look at it first.
			return self::refuse( 'order_needs_attention' );
		}
		$order_id = (int) ( $link['order_id'] ?? 0 );
		if ( $order_id < 1 ) {
			return self::refuse( 'order_not_linked' );
		}

		// 5. Re-read the order itself. This is the only source for amount,
		//    currency, mode and paid state.
		$order = self::load_order( $order_id );
		if ( ! $order ) {
			return self::refuse( 'order_unreadable' );
		}

		// 6. Invariants, all read from the order.
		if ( ! in_array( (string) ( $order->type ?? '' ), self::PAYABLE_TYPES, true ) ) {
			return self::refuse( 'order_type_unsupported' );
		}
		if ( in_array( (string) ( $order->status ?? '' ), array( 'canceled', 'cancelled', 'failed' ), true ) ) {
			return self::refuse( 'order_closed' );
		}
		if ( self::has_money( $order ) ) {
			// The whole reason advance and balance are not collected online.
			return self::refuse( 'already_part_paid' );
		}

		$amount = (int) ( $order->total_amount ?? 0 );
		if ( $amount < 1 ) {
			return self::refuse( 'nothing_to_pay' );
		}

		// A test-mode order must not be charged with live keys, or the reverse.
		// Every gateway's mode IS the store mode (Razorpay's getMode() returns
		// order_mode), so a mismatch here means the wrong credentials.
		$store_mode = NativeGatewayAvailability::mode();
		$order_mode = (string) ( $order->mode ?? '' );
		if ( '' === $order_mode || 'unknown' === $store_mode || $order_mode !== $store_mode ) {
			return self::refuse( 'mode_mismatch' );
		}

		// Gateway currency support is evaluated against the STORE currency, so
		// an order in another currency may be accepted by a gateway that cannot
		// actually settle it. Refuse rather than convert a frozen order total.
		$currency = strtoupper( (string) ( $order->currency ?? '' ) );
		if ( '' === $currency || $currency !== self::store_currency() ) {
			return self::refuse( 'currency_mismatch' );
		}

		$uuid = (string) ( $order->uuid ?? '' );
		if ( '' === $uuid ) {
			return self::refuse( 'order_unreadable' );
		}

		$url = self::native_link( $uuid );
		if ( '' === $url ) {
			return self::refuse( 'native_link_unavailable' );
		}

		return array(
			'url'          => $url,
			'order_id'     => $order_id,
			'order_uuid'   => $uuid,
			'amount_minor' => $amount,
			'currency'     => $currency,
			'gateways'     => $ready,
		);
	}

	/** True when a booking may be offered the online option at all (no order needed yet). */
	public static function is_offerable(): bool {
		return OnlinePaymentFlags::enabled( OnlinePaymentFlags::FULL )
			&& NativeGatewayAvailability::any_ready();
	}

	/**
	 * Any money at all recorded against the order.
	 *
	 * Same three-way test as CustomCheckoutGuard: the stored column, the
	 * status, and the live succeeded-transaction sum, because the column is
	 * recounted asynchronously and can still read zero. An unreadable ledger
	 * counts as money present.
	 */
	private static function has_money( $order ): bool {
		if ( (int) ( $order->total_paid ?? 0 ) > 0 || (int) ( $order->total_refund ?? 0 ) > 0 ) {
			return true;
		}
		// Only pending and failed payments may be retried; everything else
		// (paid, partially_paid, refunded, authorized, scheduled) means hands off.
		if ( ! in_array( (string) ( $order->payment_status ?? '' ), array( 'pending', 'failed' ), true ) ) {
			return true;
		}
		if ( method_exists( $order, 'getTotalPaidAmount' ) ) {
			try {
				return (int) $order->getTotalPaidAmount() > 0;
			} catch ( \Throwable $e ) {
				return true;
			}
		}
		return false;
	}

	private static function load_order( int $order_id ) {
		$class = '\\FluentCart\\App\\Models\\Order';
		if ( ! class_exists( $class ) ) {
			return null;
		}
		try {
			return $class::query()->find( $order_id ) ?: null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** FluentCart's own existing-order checkout URL. HVACB never builds one by hand. */
	private static function native_link( string $uuid ): string {
		$class = '\\FluentCart\\App\\Services\\Payments\\PaymentHelper';
		if ( ! class_exists( $class ) || ! method_exists( $class, 'getCustomPaymentLink' ) ) {
			return '';
		}
		try {
			return (string) $class::getCustomPaymentLink( $uuid );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** The store's configured currency, as the gateways themselves read it. */
	private static function store_currency(): string {
		foreach ( array(
			array( '\\FluentCart\\Api\\CurrencySettings', true ),
			array( '\\FluentCart\\Api\\StoreSettings', false ),
		) as $candidate ) {
			list( $class, $is_static ) = $candidate;
			if ( ! class_exists( $class ) ) {
				continue;
			}
			try {
				$value = $is_static ? $class::get( 'currency' ) : ( new $class() )->get( 'currency' );
				$value = strtoupper( (string) $value );
				if ( '' !== $value ) {
					return $value;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return '';
	}

	private static function refuse( string $reason ) {
		return new \WP_Error( $reason, PaymentStatePresenter::refusal( $reason ) );
	}
}
