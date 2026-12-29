<?php
namespace HVACB\Payments;

use HVACB\Commerce\SettlementRule;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * One place for the words HVACB uses about money, so the booking widget, the
 * confirmation screen, the owner panel and the emails cannot drift apart or
 * contradict each other.
 *
 * Two rules this encodes:
 *
 *  - Payment state is never conflated with booking state. A confirmed booking
 *    can be unpaid, and a paid booking can still be awaiting approval. Nothing
 *    here says anything about whether the work is scheduled or approved.
 *  - Nothing here says a payment succeeded. Only a gateway webhook, reconciled
 *    by OrderReactions, can move an order to paid, and this only reports what
 *    the order already says.
 *
 * The state vocabulary is SettlementRule's, not a parallel one. The extra keys
 * below describe situations that are not settlement states at all: waiting on a
 * provider, waiting on staff, or unable to offer online payment.
 */
final class PaymentStatePresenter {

	/** A gateway payment has been started but not yet confirmed by a webhook. */
	const PENDING_GATEWAY = 'payment_pending';

	/** A customer said they paid manually; staff have not verified it. */
	const REVIEW_NEEDED = 'review_needed';

	/** The last gateway attempt failed. The money is still collectible. */
	const FAILED = 'failed';

	/** No automated gateway can take a payment right now. */
	const GATEWAY_UNAVAILABLE = 'gateway_unavailable';

	/**
	 * Short customer-facing line for a settlement state.
	 *
	 * @param string $state A SettlementRule state, or one of this class's own.
	 */
	public static function customer( string $state ): string {
		$lines = array(
			SettlementRule::UNPAID        => __( 'Payment not received yet.', 'hvacb' ),
			SettlementRule::PARTIAL       => __( 'Part of the amount has been received.', 'hvacb' ),
			SettlementRule::PAID          => __( 'Paid in full. Thank you.', 'hvacb' ),
			SettlementRule::PART_REFUNDED => __( 'Part of this payment has been refunded.', 'hvacb' ),
			SettlementRule::REFUNDED      => __( 'This payment has been refunded.', 'hvacb' ),
			self::PENDING_GATEWAY         => __( 'We are waiting for your payment to be confirmed. This usually takes a moment.', 'hvacb' ),
			self::REVIEW_NEEDED           => __( 'Thank you. We are checking our account and will confirm shortly.', 'hvacb' ),
			self::FAILED                  => __( 'That payment did not go through. You can try again.', 'hvacb' ),
			self::GATEWAY_UNAVAILABLE     => __( 'Online payment is not available at the moment.', 'hvacb' ),
		);
		return $lines[ $state ] ?? '';
	}

	/**
	 * Short owner-facing line for a settlement state. Blunter than the
	 * customer wording, and never implies an action has been taken.
	 */
	public static function owner( string $state ): string {
		$lines = array(
			SettlementRule::UNPAID        => __( 'Nothing received.', 'hvacb' ),
			SettlementRule::PARTIAL       => __( 'Part paid. Balance outstanding.', 'hvacb' ),
			SettlementRule::PAID          => __( 'Paid in full.', 'hvacb' ),
			SettlementRule::PART_REFUNDED => __( 'Partly refunded. Check before collecting more.', 'hvacb' ),
			SettlementRule::REFUNDED      => __( 'Refunded in full.', 'hvacb' ),
			self::PENDING_GATEWAY         => __( 'Gateway payment started, not yet confirmed. Do not record a manual receipt for it.', 'hvacb' ),
			self::REVIEW_NEEDED           => __( 'Customer reported a manual payment. Verify it in your account, then record it.', 'hvacb' ),
			self::FAILED                  => __( 'Last gateway attempt failed. The amount is still collectible.', 'hvacb' ),
			self::GATEWAY_UNAVAILABLE     => __( 'No online gateway is ready. Manual methods still work.', 'hvacb' ),
		);
		return $lines[ $state ] ?? '';
	}

	/**
	 * Why a handoff was refused, in words. Keyed by the WP_Error codes
	 * BookingPaymentHandoff returns.
	 *
	 * These are written for the person who hits the refusal, so they say what
	 * to do instead rather than naming the internal condition. The two that
	 * stem from the FluentCart partial-charge limit — already_part_paid and
	 * balance collection generally — point at the business, because settling
	 * directly is genuinely the way to pay a balance here.
	 */
	public static function refusal( string $reason ): string {
		$lines = array(
			'online_payment_disabled'  => __( 'Online payment is switched off for this business.', 'hvacb' ),
			'gateway_unavailable'      => __( 'No online payment provider is ready, so this cannot be paid online yet.', 'hvacb' ),
			'booking_not_confirmed'    => __( 'This booking is not confirmed, so there is nothing to pay yet.', 'hvacb' ),
			'hold_expired'             => __( 'The time held for this payment has run out. Please start your booking again.', 'hvacb' ),
			'booking_is_enquiry'       => __( 'This is an enquiry. The business will confirm the price before any payment.', 'hvacb' ),
			'booking_is_test'          => __( 'This is a test booking and cannot take a real payment.', 'hvacb' ),
			'order_not_linked'         => __( 'This booking has no order to pay against yet.', 'hvacb' ),
			'order_needs_attention'    => __( 'This booking’s order needs staff review before it can be paid.', 'hvacb' ),
			'order_unreadable'         => __( 'The order could not be read, so no payment was started.', 'hvacb' ),
			'order_type_unsupported'   => __( 'This order type cannot be paid online yet.', 'hvacb' ),
			'order_closed'             => __( 'This order has been cancelled, so it cannot take a payment.', 'hvacb' ),
			'already_part_paid'        => __( 'A payment has already been recorded against this order. Please settle the balance directly with the business.', 'hvacb' ),
			'nothing_to_pay'           => __( 'There is nothing outstanding on this order.', 'hvacb' ),
			'mode_mismatch'            => __( 'This order was created in a different payment mode, so it cannot be charged.', 'hvacb' ),
			'currency_mismatch'        => __( 'This order is in a different currency from the store, so it cannot be charged online.', 'hvacb' ),
			'native_link_unavailable'  => __( 'The payment page could not be prepared. Please try again shortly.', 'hvacb' ),
		);
		return $lines[ $reason ] ?? __( 'This cannot be paid online right now.', 'hvacb' );
	}


	/**
	 * The state to show for an order, from figures already read off it.
	 *
	 * Takes the settlement state as the base and only overrides it where
	 * something is genuinely waiting: an unverified customer report, or a
	 * failed last attempt on an order where nothing has landed.
	 *
	 * @param int  $total    Order total, minor units.
	 * @param int  $paid     Confirmed paid, minor units.
	 * @param int  $refunded Refunded, minor units.
	 * @param bool $reported A customer report is awaiting staff verification.
	 * @param bool $failed   The last gateway attempt failed.
	 */
	public static function state_for( int $total, int $paid, int $refunded, bool $reported = false, bool $failed = false ): string {
		$state = SettlementRule::state( $total, $paid, $refunded );
		if ( SettlementRule::UNPAID !== $state ) {
			return $state;
		}
		if ( $reported ) {
			return self::REVIEW_NEEDED;
		}
		if ( $failed ) {
			return self::FAILED;
		}
		return $state;
	}
}
