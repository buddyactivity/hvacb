<?php
namespace HVACB\Payments;

use HVACB\Booking\BookingRepository;
use HVACB\Commerce\OrderException;
use HVACB\Commerce\OrderReactions;
use HVACB\Commerce\PaymentWriter;

defined( 'ABSPATH' ) || exit;

/**
 * Single payment-review service for Booking Detail, Payments to Check and
 * authenticated remote action links. FluentCart remains the ONLY money ledger.
 * Never call this from a timer or from a customer's "I have paid" button.
 */
final class PaymentReview {
	public static function authorized( int $actor, array $booking ): bool {
		$user = $actor ? get_userdata( $actor ) : null;
		if ( ! $user || ! user_can( $user, 'hvacb_manage_payments' ) ) { return false;
		}
		if ( in_array( 'hvacb_staff', (array) $user->roles, true ) ) {
			global $wpdb;
			$staff_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE wordpress_user_id = %d AND status = 'active' LIMIT 1", $actor
			) );
			return $staff_id > 0 && $staff_id === (int) ( $booking['staff_id'] ?? 0 );
		}
		return true;
	}

	/**
	 * Least privilege: opt-in cash only, only for the active technician assigned
	 * to this booking. This does not grant finance dashboard access, UPI review,
	 * refunds, or another person's booking. WordPress roles are unchanged.
	 */
	public static function authorized_assigned_cash( int $actor, array $booking ): bool {
		if ( ! PaymentSettings::get()['assigned_staff_cash_links'] ||
			'success' !== (string) ( $booking['status'] ?? '' ) ||
			! empty( $booking['is_test'] ) || ! empty( $booking['is_enquiry'] ) ||
			'completed' !== (string) ( $booking['fulfilment_status'] ?? '' ) ) { return false;
		}
		$user = $actor ? get_userdata( $actor ) : null;
		if ( ! $user || ! in_array( 'hvacb_staff', (array) $user->roles, true ) ||
			! user_can( $user, 'hvacb_manage_bookings' ) ) { return false;
		}
		global $wpdb;
		$staff_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE wordpress_user_id = %d AND status = 'active' LIMIT 1", $actor
		) );
		return $staff_id > 0 && $staff_id === (int) ( $booking['staff_id'] ?? 0 );
	}

	/** Dedicated entry point used ONLY by the one-time cash link handler. */
	public static function record_cash_from_link( int $booking_id, int $amount_minor, int $actor ) {
		return self::record_received( $booking_id, $amount_minor, 'offline_payment', $actor, true );
	}

	/** Staff attestation: a verified receipt in their bank/cash records. */
	public static function review_report( int $booking_id, bool $received, int $actor ) {
		return self::with_booking_lock( $booking_id, static function () use ( $booking_id, $received, $actor ) {
			$repo = new BookingRepository();
			$b = $repo->find( $booking_id );
			if ( ! $b || ! self::authorized( $actor, $b ) ) { return new \WP_Error( 'not_allowed', __( 'You cannot review this booking payment.', 'hvacb' ) );
			}
			if ( 'success' !== (string) $b['status'] || 'reported' !== (string) $b['payment_evidence_status'] ) {
				return new \WP_Error( 'nothing_to_review', __( 'There is no pending payment report to review.', 'hvacb' ) );
			}
			if ( $received ) {
				$link = $repo->order_link( $booking_id );
				if ( ! $link || empty( $link['order_id'] ) ) { return new \WP_Error( 'no_order', __( 'The booking has no order.', 'hvacb' ) );
				}
				$native_class = '\\FluentCart\\App\\Models\\Order';
				if ( class_exists( $native_class ) ) {
					$native = $native_class::query()->find( (int) $link['order_id'] );
					if ( ! $native || (int) ( $native->total_refund ?? 0 ) > 0 ||
						(string) $native->currency !== (string) $b['currency'] ||
						(int) $native->total_amount - (int) $native->total_paid !== (int) $b['total_minor'] - (int) $b['paid_minor'] ) {
						return new \WP_Error( 'balance_out_of_sync', __( 'This order has changed or been refunded. Review it before accepting the reported payment.', 'hvacb' ) );
					}
				}
				try {
					( new PaymentWriter() )->record( (int) $link['order_id'], (int) $b['payment_reported_minor'],
						(string) $b['payment_reported_method'], 'booking-' . $booking_id . '-reported' );
				} catch ( OrderException $e ) {
					return new \WP_Error( $e->error_code(), __( 'Payment could not be recorded on the order.', 'hvacb' ) );
				}
			}
			$repo->update( $booking_id, array(
				'payment_evidence_status' => $received ? 'accepted' : 'declined',
				'payment_reviewed_at' => current_time( 'mysql', true ),
				'payment_reviewed_by' => $actor,
			) );
			if ( $received ) { OrderReactions::reconcile( (int) $link['order_id'] );
			}
			\HVACB\Automation\WorkflowEvents::log( $b, 'payment_report_reviewed', 'Customer payment report reviewed',
				( $received ? 'Receipt attested' : 'Receipt not found' ) . ' by authorized user #' . $actor . '.',
				( $received ? 'received:' : 'declined:' ) . (string) ( $b['payment_reported_at'] ?? '' ) );
			$reviewed_booking = $repo->find( $booking_id );
			do_action( 'hvacb_booking_payment_reviewed', $reviewed_booking );
			// Money was posted by FluentCart and explicitly attested here.
			// Reconciliation may have run before the evidence was accepted;
			// the native partial notice is idempotent across both event routes.
			if ( $received && is_array( $reviewed_booking ) ) {
				do_action( 'hvacb_booking_partial_payment_recorded',
					$reviewed_booking, (int) ( $reviewed_booking['paid_minor'] ?? 0 ) );
			}
			return true;
		} );
	}

	/** An authorized person has actually received a cash, bank or UPI amount. */
	public static function record_received( int $booking_id, int $amount_minor, string $method, int $actor, bool $from_cash_link = false ) {
		return self::with_booking_lock( $booking_id, static function () use ( $booking_id, $amount_minor, $method, $actor, $from_cash_link ) {
			$repo = new BookingRepository();
			$b = $repo->find( $booking_id );
			if ( ! $b || !( self::authorized( $actor, $b ) || ( $from_cash_link && 'offline_payment' === $method && self::authorized_assigned_cash( $actor, $b ) ) ) ) { return new \WP_Error( 'not_allowed', __( 'You cannot record this booking payment.', 'hvacb' ) );
			}
			$allowed = array( 'upi_manual', 'offline_payment', 'bank_transfer', 'other' );
			// A claimed transfer is an unresolved financial exception, not permission
			// to create a second offline credit through a different action.
			if ( 'reported' === (string) ( $b['payment_evidence_status'] ?? '' ) ) {
				return new \WP_Error( 'payment_report_pending', __( 'Review the pending customer payment report before recording another receipt.', 'hvacb' ) );
			}
			if ( in_array( (string) ( $b['payment_state'] ?? '' ), array( 'refunded', 'part_refunded' ), true ) ) {
				return new \WP_Error( 'refund_review_required', __( 'This booking has a refund. Review the original order before recording another payment.', 'hvacb' ) );
			}
			if ( 'success' !== (string) $b['status'] || ! in_array( $method, $allowed, true ) || $amount_minor < 1 ||
				$amount_minor > max( 0, (int) $b['total_minor'] - (int) $b['paid_minor'] ) ) {
				return new \WP_Error( 'invalid_amount', __( 'Choose a valid payment method and amount within the outstanding balance.', 'hvacb' ) );
			}
			$link = $repo->order_link( $booking_id );
			if ( ! $link || empty( $link['order_id'] ) ) { return new \WP_Error( 'no_order', __( 'The booking has no order.', 'hvacb' ) );
			}
			// Native order is the authority: a refund can arrive before HVACB's mirror reconciles.
			$native_class = '\\FluentCart\\App\\Models\\Order';
			if ( class_exists( $native_class ) ) {
				$native_order = $native_class::query()->find( (int) $link['order_id'] );
				if ( $native_order && (int) ( $native_order->total_refund ?? 0 ) > 0 ) {
					return new \WP_Error( 'refund_review_required', __( 'The order has a refund. Review its transactions before recording another receipt.', 'hvacb' ) );
				}
				if ( $native_order ) {
					$native_due = max( 0, (int) $native_order->total_amount - (int) $native_order->total_paid );
					$booking_due = max( 0, (int) $b['total_minor'] - (int) $b['paid_minor'] );
					if ( $native_due !== $booking_due || (string) $native_order->currency !== (string) $b['currency'] ) {
						return new \WP_Error( 'balance_out_of_sync', __( 'The order balance has changed. Refresh the booking before recording money.', 'hvacb' ) );
					}
				}
			}
			try {
				( new PaymentWriter() )->record( (int) $link['order_id'], $amount_minor, $method,
					'booking-' . $booking_id . '-manual-' . ( (int) $b['paid_minor'] + $amount_minor ) );
			} catch ( OrderException $e ) {
				return new \WP_Error( $e->error_code(), __( 'Payment could not be recorded on the order.', 'hvacb' ) );
			}
			// A manual receipt is an attestation by this actor, not provider proof.
			if ( 'reported' === (string) $b['payment_evidence_status'] ) {
				$repo->update( $booking_id, array(
					'payment_evidence_status' => 'accepted',
					'payment_reviewed_at' => current_time( 'mysql', true ),
					'payment_reviewed_by' => $actor,
				) );
			}
			OrderReactions::reconcile( (int) $link['order_id'] );
			\HVACB\Automation\WorkflowEvents::log( $b, 'payment_manual_recorded', 'Manual payment recorded on the order',
				'An authorized user #' . $actor . ' recorded ' . (int) $amount_minor . ' minor units by ' . $method . ' on the order.',
				(string) ( (int) $b['paid_minor'] + $amount_minor ) );
			$updated_booking = $repo->find( $booking_id );
			do_action( 'hvacb_booking_manual_payment_recorded', $updated_booking );
			// Manual receipts use the same positive partial guard and notice key.
			if ( is_array( $updated_booking ) ) {
				do_action( 'hvacb_booking_partial_payment_recorded',
					$updated_booking, (int) ( $updated_booking['paid_minor'] ?? 0 ) );
			}
			return true;
		} );
	}

	/** Serialize manual payments on one booking: transaction reference alone is not unique in FluentCart. */
	private static function with_booking_lock( int $id, callable $operation ) {
		global $wpdb;
		$name = substr( $wpdb->prefix . 'hvacb_manual_payment_' . absint( $id ), 0, 64 );
		$acquired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) );
		if ( 1 !== $acquired ) {
			return new \WP_Error( 'payment_busy', __( 'Another payment action is in progress. Refresh and try again.', 'hvacb' ) );
		}
		try {
			return $operation();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

}
