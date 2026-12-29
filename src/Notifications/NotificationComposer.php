<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Builds safe, factual summaries when a queued batch becomes due.
 * Never trusts historical "payment received" facts without today's FluentCart
 * order balance and refund state. Never publishes financial changes.
 */
final class NotificationComposer {
	public static function compose( array $batch ): array {
		$business_id = (int) ( $batch['business_id'] ?? 0 );
		$uid = (int) ( $batch['recipient_user_id'] ?? 0 );
		$principal = $uid ? RecipientAccess::principal_for( $uid ) : null;
		if ( ! $principal || (int) $principal['business_id'] !== $business_id ||
			$principal['type'] !== (string) ( $batch['recipient_type'] ?? '' ) ) {
			return array( 'valid' => false, 'reason' => 'recipient_revoked' );
		}
		global $wpdb;
		$members = $wpdb->prefix . 'hvacb_notification_batch_events';
		$decisions = $wpdb->prefix . 'hvacb_notification_decisions';
		$events = $wpdb->prefix . 'hvacb_notification_events';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.event_type,e.subject_id,e.id FROM {$members} m
			INNER JOIN {$decisions} d ON d.id=m.decision_id AND d.business_id=m.business_id
			INNER JOIN {$events} e ON e.id=d.event_id AND e.business_id=d.business_id
			WHERE m.business_id=%d AND m.batch_id=%d AND d.recipient_user_id=%d
			ORDER BY e.id DESC LIMIT 60",
			$business_id, (int) $batch['id'], $uid
		), ARRAY_A ) ?: array();
		if ( ! $rows ) { return array( 'valid' => false, 'reason' => 'no_events' );
		}
		$repo = new BookingRepository();
		$valid = array();
		$bookings = array();
		foreach ( $rows as $e ) {
			$booking_id = (int) $e['subject_id'];
			if ( ! isset( $bookings[ $booking_id ] ) ) {
				$bookings[ $booking_id ] = $repo->find( $booking_id );
			}
			$booking = $bookings[ $booking_id ];
			if ( ! is_array( $booking ) ||
				! RecipientAccess::can_read_booking( $uid, $booking ) ||
				! self::current( (string) $e['event_type'], $booking, $repo ) ) { continue;
			}
			$valid[] = array( 'event_type' => (string) $e['event_type'], 'booking_id' => $booking_id );
		}
		if ( ! $valid ) { return array( 'valid' => false, 'reason' => 'all_events_superseded' );
		}
		$types = array_column( $valid, 'event_type' );
		$one = $valid[0]['event_type']; // most recently published, still valid.
		$unique_bookings = array_unique( array_column( $valid, 'booking_id' ) );
		if ( 0 === strpos( (string) $batch['batch_key'], 'daily:digest:' ) ) {
			$count = count( $unique_bookings );
			return self::message( 'Your daily booking summary',
				sprintf( '%d bookings have updates. Open your inbox to review what matters.', $count ),
				count( $valid ), 'digest' );
		}
		if ( 0 === strpos( (string) $batch['batch_key'], 'approval:' ) ) {
			$count = count( $unique_bookings );
			return self::message( $count > 1 ? 'Bookings need attention' : 'Booking needs approval',
				$count > 1 ? sprintf( '%d bookings are awaiting a decision. View your booking queue.', $count )
					: 'A booking needs approval. Open your booking queue.', count( $valid ), 'approvals' );
		}
		if ( in_array( 'booking.cancelled', $types, true ) ) {
			return self::message( 'Booking cancelled', 'The booking has been cancelled. View the latest details.', count( $valid ), 'booking' );
		}
		if ( in_array( 'payment.refunded', $types, true ) ) {
			return self::message( 'Refund update', 'A refund has been recorded. Open the secure booking details.', count( $valid ), 'payments' );
		}
		if ( in_array( 'payment.failed', $types, true ) ) {
			return self::message( 'Payment needs attention', 'There is a payment issue. View the secure booking details.', count( $valid ), 'payments' );
		}
		if ( in_array( 'booking.rescheduled', $types, true ) ) {
			return self::message( 'Booking time changed', 'Your booking schedule was updated. View the latest date and time.', count( $valid ), 'booking' );
		}
		if ( in_array( 'service.completed', $types, true ) && in_array( 'payment.settled', $types, true ) ) {
			$body = 'Your payment is recorded and your service is complete. View your booking.';
			// Combine a verified native myCred award into the SAME closeout
			// notification, never a third speculative loyalty push.
			if ( 'customer' === (string) $principal['type'] && 1 === count( $unique_bookings ) ) {
				$booking_id = (int) reset( $unique_bookings );
				$link = $repo->order_link( $booking_id );
				if ( ! empty( $link['order_id'] ) ) {
					try {
						$award = \HVACB\Loyalty\BookingPointIntegrity::posted_for_order(
							$booking_id, (int) $link['order_id']
						);
						if ( $award && (int) $award['user_id'] === $uid &&
							(int) $award['points'] > 0 ) {
							$body = 'Your service is complete, your payment is recorded and your loyalty points were credited. View your booking.';
						}
					} catch ( \Throwable $e ) {
						// Missing/ambiguous native history must never invent an award
						// or stop a verified booking/payment notification.
					}
				}
			}
			return self::message( 'Your service is complete', $body,
				count( $valid ), 'booking' );
		}
		if ( 'payment.settled' === $one ) {
			return self::message( 'Payment confirmed', 'Your payment is recorded. Your receipt is available in your booking.', count( $valid ), 'payments' );
		}
		if ( in_array( 'service.completed', $types, true ) ) {
			return self::message( 'Service update', 'Your service has been marked complete. View your booking for the current balance.', count( $valid ), 'booking' );
		}
		if ( 'service.start_due' === $one ) {
			return self::message( 'Has the job started?', 'A job is due to start. Open it to start the service.', count( $valid ), 'booking' );
		}
		if ( 'service.complete_due' === $one ) {
			$pay   = $bookings[ (int) $valid[0]['booking_id'] ] ?? array();
			$owing = is_array( $pay ) && $pay && class_exists( '\HVACB\Commerce\CompletionPayment' ) && '' === \HVACB\Commerce\CompletionPayment::skip_reason( $pay );
			return self::message( 'Is the job finished?',
				$owing ? 'The job may be done. Open it to finish it or ask for more time. A payment balance may still be due.'
					: 'The job may be done. Open it to finish it or ask for more time.', count( $valid ), 'booking' );
		}
		if ( 'cash.confirm_due' === $one ) {
			return self::message( 'Payment to collect', 'A completed job still has a balance due. Open it to collect and record the payment.', count( $valid ), 'booking' );
		}
		if ( 'payment.review_due' === $one ) {
			return self::message( 'Payment to check', 'A customer reported a payment. Check your records, then confirm it in the booking.', count( $valid ), 'booking' );
		}
		if ( 'staff.assigned' === $one ) {
			$job  = $bookings[ (int) $valid[0]['booking_id'] ] ?? array();
			$wait = is_array( $job ) && 'requested' === (string) ( $job['confirmation_status'] ?? '' );
			return self::message( 'New job assigned to you', $wait ? 'A booking has been assigned to you. It is still waiting for approval. Open it for the details.' : 'A booking has been assigned to you. Open it for the details.', count( $valid ), 'booking' );
		}
		if ( 'booking.needs_assignment' === $one ) {
			return self::message( 'Booking needs a team member', 'A confirmed booking is waiting to be assigned. Open your booking queue.', count( $valid ), 'booking' );
		}
		if ( 'booking.in_queue' === $one ) {
			return self::message( 'Booking waiting to be taken', 'A confirmed booking has nobody on it yet. Open the booking list to take it.', count( $valid ), 'booking' );
		}
		if ( 'booking.confirmed' === $one ) {
			return self::message( 'Booking confirmed', 'Your appointment is confirmed. View the latest details.', count( $valid ), 'booking' );
		}
		return self::message( EventRegistry::title( $one, (string) $batch['recipient_type'] ),
			'There is an update to your booking.', count( $valid ), 'booking' );
	}

	private static function message( string $title, string $body, int $count, string $topic ): array {
		return array( 'valid' => true, 'title' => $title, 'body' => $body,
			'events_combined' => $count, 'category' => $topic );
	}

	/** Guards against inaccurate historical status and inferred settlement. */
	private static function current( string $type, array $b, BookingRepository $repo ): bool {
		$status = (string) ( $b['status'] ?? '' );
		if ( 0 === strpos( $type, 'quote.' ) ) {
			$quote = \HVACB\Booking\QuoteDrafts::for_booking( (int) $b['id'] );
			if ( ! $quote ) { return false;
			}
			$required = array( 'quote.sent' => 'sent', 'quote.approved' => 'approved',
				'quote.declined' => 'declined', 'quote.changes_requested' => 'changes_requested', 'quote.ordered' => 'ordered' );
			return (string) $quote['status'] === (string) ( $required[$type] ?? '' );
		}
		if ( 'booking.cancelled' === $type ) { return in_array( $status, array( 'cancelled', 'canceled' ), true );
		}
		// A native FluentCart refund can correctly occur after cancellation.
		if ( 'payment.refunded' !== $type && 'success' !== $status ) { return false;
		}
		if ( 'booking.requested' === $type ) { return 'requested' === (string) ( $b['confirmation_status'] ?? '' );
		}
		if ( 'booking.confirmed' === $type ) { return 'confirmed' === (string) ( $b['confirmation_status'] ?? '' );
		}
		if ( 'service.completed' === $type ) { return 'completed' === (string) ( $b['fulfilment_status'] ?? '' );
		}
		if ( 'service.start_due' === $type ) {
			return 'confirmed' === (string) ( $b['confirmation_status'] ?? '' ) && 'not_started' === (string) ( $b['fulfilment_status'] ?? '' ) && empty( $b['is_enquiry'] );
		}
		if ( 'service.complete_due' === $type ) {
			return 'confirmed' === (string) ( $b['confirmation_status'] ?? '' ) && 'in_progress' === (string) ( $b['fulfilment_status'] ?? '' );
		}
		if ( 'cash.confirm_due' === $type ) {
			return 'completed' === (string) ( $b['fulfilment_status'] ?? '' ) && class_exists( '\HVACB\Commerce\CompletionPayment' ) && '' === \HVACB\Commerce\CompletionPayment::skip_reason( $b );
		}
		if ( 'payment.review_due' === $type ) {
			return 'reported' === (string) ( $b['payment_evidence_status'] ?? '' );
		}
		if ( 'staff.assigned' === $type ) {
			// A person set to a booking that still waits for approval is told too (the alert says it is waiting).
			$state = (string) ( $b['confirmation_status'] ?? '' );
			return ( 'confirmed' === $state || ( 'requested' === $state && empty( $b['is_enquiry'] ) ) ) && (int) ( $b['staff_id'] ?? 0 ) > 0 &&
				'suggested' !== (string) ( $b['staff_source'] ?? '' ) && 'completed' !== (string) ( $b['fulfilment_status'] ?? '' );
		}
		if ( 'booking.needs_assignment' === $type ) {
			return 'confirmed' === (string) ( $b['confirmation_status'] ?? '' ) && 'not_started' === (string) ( $b['fulfilment_status'] ?? '' ) &&
				empty( $b['is_enquiry'] ) && ( empty( $b['staff_id'] ) || 'suggested' === (string) ( $b['staff_source'] ?? '' ) );
		}
		// Still waiting in the shared queue: nobody has taken it, and the business still runs one.
		if ( 'booking.in_queue' === $type ) {
			return 'confirmed' === (string) ( $b['confirmation_status'] ?? '' ) && 'not_started' === (string) ( $b['fulfilment_status'] ?? '' ) &&
				empty( $b['is_enquiry'] ) && \HVACB\Team\AssignmentRules::is_unassigned( $b ) &&
				\HVACB\Team\AssignmentRules::SHARED === \HVACB\Team\Assignment::mode();
		}
		if ( 'booking.rescheduled' === $type ) { return true; // UI loads latest time, not stale event time.
		}
		// An outstanding balance alone does not prove a currently failed
		// gateway attempt. Until we have native gateway failure-state proof,
		// do not release historical failed-payment alerts.
		if ( 'payment.failed' === $type ) { return false;
		}
		if ( in_array( $type, array( 'payment.settled', 'payment.refunded' ), true ) ) {
			$link = $repo->order_link( (int) $b['id'] );
			if ( empty( $link['order_id'] ) || ! class_exists( '\FluentCart\App\Models\Order' ) ) { return false;
			}
			$order = \FluentCart\App\Models\Order::query()->find( (int) $link['order_id'] );
			if ( ! $order || (string) $order->currency !== (string) $b['currency'] ) { return false;
			}
			if ( 'payment.refunded' === $type ) { return (int) ( $order->total_refund ?? 0 ) > 0;
			}
			return (int) ( $order->total_refund ?? 0 ) === 0 &&
				(int) $order->total_amount > 0 &&
				(int) $order->total_paid >= (int) $order->total_amount;
		}
		return false;
	}
}
