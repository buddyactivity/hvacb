<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: which "next step" a booking needs. Same rules, in the same priority order, as the
 * Next step panel at the top of the booking screen (Admin\Bookings\BookingNextStep), so the
 * All Bookings list never suggests something the booking screen does not.
 *
 * Inputs: the booking row, its quote row (or null) and its primary order link (or null).
 */
final class NextStep {

	/** @param array|null|false $quote @param array|null|false $link */
	public static function key( array $b, $quote, $link ): string {
		$quote_status = is_array( $quote ) ? (string) ( $quote['status'] ?? '' ) : '';
		$link_state   = is_array( $link ) ? (string) ( $link['state'] ?? '' ) : '';
		$has_order    = is_array( $link ) && ! empty( $link['order_id'] );

		if ( 'needs_attention' === $link_state || 'attention' === $quote_status ) { return 'recheck';
		}
		if ( in_array( (string) ( $b['status'] ?? '' ), array( 'cancelled', 'failed' ), true ) ) { return 'closed';
		}
		if ( 'reported' === (string) ( $b['payment_evidence_status'] ?? 'none' ) ) { return 'verify_payment';
		}
		if ( 'draft' === $quote_status ) { return 'prepare_quote';
		}
		if ( 'approved' === $quote_status && ! $has_order ) { return 'convert_quote';
		}
		if ( 'sent' === $quote_status ) { return 'await_quote';
		}
		if ( 'requested' === (string) ( $b['confirmation_status'] ?? '' ) ) { return 'review_request';
		}
		if ( 'in_progress' === (string) ( $b['fulfilment_status'] ?? '' ) ) { return 'in_progress';
		}
		if ( 'completed' === (string) ( $b['fulfilment_status'] ?? '' ) && empty( $b['is_enquiry'] ) &&
			(int) ( $b['paid_minor'] ?? 0 ) < (int) ( $b['total_minor'] ?? 0 ) ) { return 'remaining_payment';
		}
		if ( empty( $b['is_enquiry'] ) && $has_order ) { return 'manage_work';
		}
		return 'review';
	}

	/** The section of the booking screen this step points at. */
	public static function target( string $key ): string {
		switch ( $key ) {
			case 'recheck':
			case 'manage_work':      return '#hvacb-work';
			case 'closed':           return '#hvacb-records';
			case 'verify_payment':   return '#hvacb-payment-review';
			case 'prepare_quote':
			case 'convert_quote':
			case 'await_quote':      return '#hvacb-quotation';
			case 'remaining_payment': return '#hvacb-payment';
		}
		return '#hvacb-service';
	}
}
