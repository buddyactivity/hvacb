<?php
namespace HVACB\Automation;

use HVACB\Booking\BookingRepository;
use HVACB\Payments\PaymentSettings;

defined( 'ABSPATH' ) || exit;

/**
 * A reported manual payment remains unverified until an authorized human
 * attests receipt or FluentCart has an actual verified provider settlement.
 * Never creates transactions from a report or from passage of time.
 */
final class WorkflowPayment {
	const DUE = 'hvacb_payment_report_review_due';
	const CASH_DUE = 'hvacb_final_cash_confirmation_due';

	public static function register(): void {
		add_action( 'hvacb_payment_reported', array( __CLASS__, 'on_reported' ), 35, 1 );
		add_action( 'hvacb_booking_completed', array( __CLASS__, 'on_completed' ), 60, 1 );
		add_action( self::CASH_DUE, array( __CLASS__, 'cash_due' ), 10, 4 );
		add_action( self::DUE, array( __CLASS__, 'due' ), 10, 3 );
	}

	public static function on_reported( $booking ): void {
		if ( ! is_array( $booking ) || ! empty( $booking['is_test'] ) ||
			'reported' !== (string) ( $booking['payment_evidence_status'] ?? '' ) ) { return;
		}
		$s = PaymentSettings::get();
		switch ( $s['payment_report_policy'] ) {
			case 'one_tap':
				WorkflowActionLinks::send( $booking, 'payment_report' );
				break;
			case 'timed':
				$due = time() + (int) $s['payment_review_delay_hours'] * HOUR_IN_SECONDS;
				$args = array( (int) $booking['id'], (string) $booking['booking_id'], (string) $booking['payment_reported_at'] );
				if ( ! wp_next_scheduled( self::DUE, $args ) ) { wp_schedule_single_event( $due, self::DUE, $args );
				}
				break;
			case 'automatic':
				WorkflowEvents::log( $booking, 'payment_requires_evidence', 'Customer payment report needs verification',
					'Automatic settlement uses verified transactions only; this customer report still needs review.',
					(string) $booking['payment_reported_at'] );
				break;
			default:
				// Manual review remains available on single Booking and Payments to Check.
				break;
		}
	}


	/**
	 * A completed service with money owed may prompt a recipient to attest cash.
	 * Never marks money received by itself; every credit requires a separate
	 * authorized, expiring action or verified gateway settlement.
	 */
	public static function on_completed( $booking ): void {
		if ( ! is_array( $booking ) || 'success' !== (string) ( $booking['status'] ?? '' ) ||
			! empty( $booking['is_test'] ) || ! empty( $booking['is_enquiry'] ) ||
			'completed' !== (string) ( $booking['fulfilment_status'] ?? '' ) ||
			(int) ( $booking['total_minor'] ?? 0 ) <= (int) ( $booking['paid_minor'] ?? 0 ) ) { return;
		}

		$settings = PaymentSettings::get();
		$mode = (string) $settings['final_payment_policy'];
		if ( in_array( $mode, array( 'automatic', 'one_tap' ), true ) ) {
			WorkflowActionLinks::send( $booking, 'cash_received' );
		} elseif ( 'timed' === $mode ) {
			$args = array(
				(int) $booking['id'], (string) $booking['booking_id'],
				(string) ( $booking['completed_at'] ?? '' ),
				max( 0, (int) $booking['total_minor'] - (int) $booking['paid_minor'] ),
			);
			if ( ! wp_next_scheduled( self::CASH_DUE, $args ) ) {
				wp_schedule_single_event( time() + (int) $settings['final_payment_delay_minutes'] * MINUTE_IN_SECONDS, self::CASH_DUE, $args );
			}
		}
	}

	/** Delay preserves the original completion snapshot and never sends stale links. */
	public static function cash_due( $id, $reference, $completed, $balance ): void {
		$b = ( new BookingRepository() )->find( absint( $id ) );
		if ( ! is_array( $b ) || (string) $b['booking_id'] !== (string) $reference ||
			(string) ( $b['completed_at'] ?? '' ) !== (string) $completed ||
			(int) $b['total_minor'] - (int) $b['paid_minor'] !== (int) $balance ) { return;
		}
		WorkflowActionLinks::send( $b, 'cash_received' );
	}

	public static function due( $id, $reference, $reported ): void {
		$b = ( new BookingRepository() )->find( absint( $id ) );
		if ( ! is_array( $b ) || (string) $b['booking_id'] !== (string) $reference ||
			(string) ( $b['payment_reported_at'] ?? '' ) !== (string) $reported ||
			'success' !== (string) $b['status'] ||
			'reported' !== (string) $b['payment_evidence_status'] ) { return;
		}
		WorkflowEvents::log( $b, 'payment_review_overdue', 'Customer payment report overdue',
			'An unverified UPI/bank payment report is still awaiting review. Check the bank or cash record before recording receipt.',
			(string) $reported );
	}
}
