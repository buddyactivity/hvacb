<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: how a booking's state is worded and coloured on screen. One place, so
 * the list, the detail page and any future widget always agree.
 * Tones map to CSS classes hvacb-badge--{tone}.
 */
final class BookingStatus {

	/** @return array{0:string,1:string} label, tone */
	public static function lifecycle( array $b ): array {
		if ( 'failed' === $b['status'] ) {    return array( 'Failed', 'danger' );
		}
		if ( 'pending' === $b['status'] ) {   return array( 'Creating', 'muted' );
		}
		if ( 'awaiting_payment' === $b['status'] ) { return array( 'Awaiting payment', 'muted' );
		}
		if ( 'cancelled' === $b['status'] ) { return array( 'declined' === $b['confirmation_status'] ? 'Declined' : 'Cancelled', 'muted' );
		}
		if ( 'requested' === $b['confirmation_status'] ) { return array( 'Needs approval', 'warning' );
		}
		switch ( $b['fulfilment_status'] ) {
			case 'completed':   return array( 'Completed', 'success' );
			case 'in_progress': return array( 'In progress', 'info' );
			case 'no_show':     return array( 'No-show', 'danger' );
		}
		return array( 'Confirmed', 'info' );
	}

	/** @return array{0:string,1:string} */
	public static function payment( array $b ): array {
		if ( ! empty( $b['is_enquiry'] ) ) { return array( 'Enquiry, no order yet', 'info' );
		}
		if ( 'reported' === ( $b['payment_evidence_status'] ?? 'none' ) ) { return array( 'Payment to review', 'warning' );
		}
		switch ( $b['payment_state'] ) {
			case 'paid':          return array( 'Paid', 'success' );
			case 'partial':       return array( 'Part paid', 'warning' );
			case 'part_refunded': return array( 'Part refunded', 'info' );
			case 'refunded':      return array( 'Refunded', 'muted' );
		}
		return array( 'Unpaid', 'muted' );
	}

	/** Money left to collect (never negative). */
	public static function balance_due( array $b ): int {
		return max( 0, (int) $b['total_minor'] - (int) $b['paid_minor'] );
	}

	/** Button labels for lifecycle actions. */
	public static function action_label( string $action ): string {
		$labels = array(
			'confirm' => 'Confirm', 'begin' => 'Start service', 'complete' => 'Mark completed', 'no_show' => 'Mark no-show',
			'reschedule' => 'Reschedule', 'decline' => 'Decline', 'cancel' => 'Cancel booking',
		);
		return $labels[ $action ] ?? ucfirst( str_replace( '_', ' ', $action ) );
	}

	/** Actions that cannot be undone, so the screen asks first. */
	public static function is_destructive( string $action ): bool {
		return in_array( $action, array( 'decline', 'cancel', 'no_show' ), true );
	}
}
