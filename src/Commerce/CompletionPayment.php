<?php
namespace HVACB\Commerce;

use HVACB\Payments\PaymentReview;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Owner choice "When a job is marked complete, record the payment too" (manual | ask | auto).
 * Only a person pressing Mark complete can trigger it; timed or presumed completion never
 * records money. The money itself is written by PaymentReview::record_received, so every
 * existing check (permission, pending report, refund, balance in sync) still applies.
 */
final class CompletionPayment {
	public static function mode(): string {
		return (string) OrderCompletionPolicy::settings()['payment_on_complete'];
	}

	/** Outstanding balance in minor units, from the booking record. */
	public static function due( array $b ): int {
		return max( 0, (int) ( $b['total_minor'] ?? 0 ) - (int) ( $b['paid_minor'] ?? 0 ) );
	}

	/** Empty when a balance can be recorded now; otherwise a plain reason. */
	public static function skip_reason( array $b ): string {
		if ( 'success' !== (string) ( $b['status'] ?? '' ) || ! empty( $b['is_enquiry'] ) || ! empty( $b['is_test'] ) ) { return 'not_a_job';
		}
		if ( 'reported' === (string) ( $b['payment_evidence_status'] ?? '' ) ) { return 'report_pending';
		}
		if ( in_array( (string) ( $b['payment_state'] ?? '' ), array( 'refunded', 'part_refunded' ), true ) ) { return 'refund';
		}
		if ( self::due( $b ) < 1 ) { return 'nothing_due';
		}
		return '';
	}

	/** Short amount for prompts, for example "INR 1,500.00". */
	public static function label( array $b ): string {
		return trim( (string) ( $b['currency'] ?? '' ) . ' ' . number_format_i18n( self::due( $b ) / 100, 2 ) );
	}

	/**
	 * Record the outstanding balance as collected at the visit.
	 *
	 * @return true|\WP_Error|null null when there was nothing to do (reason is not an error).
	 */
	public static function record( int $booking_id, int $actor, string $method = '' ) {
		$b = ( new \HVACB\Booking\BookingRepository() )->find( $booking_id );
		if ( ! $b || '' !== self::skip_reason( $b ) ) { return null;
		}
		if ( ! in_array( $method, array( 'upi_manual', 'offline_payment', 'bank_transfer', 'other' ), true ) ) {
			// No choice made: follow how the customer said they would pay (UPI or bank plan), otherwise cash at the visit.
			$method = \HVACB\Payments\PaymentChoice::expected( $b )['method'] ?: 'offline_payment';
		}
		$result = PaymentReview::record_received( $booking_id, self::due( $b ), $method, $actor );
		if ( true === $result ) {
			\HVACB\Automation\WorkflowEvents::log(
				$b, 'payment_recorded_on_completion', 'Balance recorded when the job was completed',
				'User #' . $actor . ' completed the job and the outstanding balance of ' . self::due( $b ) . ' minor units was recorded as collected.',
				'complete-pay-' . $booking_id . '-' . self::due( $b )
			);
		}
		return $result;
	}
}
