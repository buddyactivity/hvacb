<?php
namespace HVACB\Team;

use HVACB\Booking\BookingRepository;
use HVACB\Notifications\NotificationJournal;

defined( 'ABSPATH' ) || exit;

/**
 * Feeds assignment facts into the existing Smart Notification Engine journal.
 * Observes only; a failure here never affects booking, payment or assignment.
 */
final class AssignmentNotices {

	public static function register(): void {
		add_action( 'hvacb_booking_staff_assigned', array( __CLASS__, 'assigned' ), 90, 3 );
		add_action( 'hvacb_booking_created', array( __CLASS__, 'booked' ), 90, 1 );
		add_action( 'hvacb_booking_confirmed', array( __CLASS__, 'booked' ), 90, 1 );
	}

	/**
	 * A person was assigned, changed or removed. When the booking is left with nobody, the owner is told (I assign each
	 * booking) or the whole team is (shared queue).
	 */
	public static function assigned( $booking, $previous = null, $source = '' ): void {
		if ( ! is_array( $booking ) || empty( $booking['id'] ) ) { return;
		}
		$staff = (int) ( $booking['staff_id'] ?? 0 );
		$rev   = $staff . ':' . (string) ( $booking['updated_at'] ?? '' );
		if ( $staff > 0 && 'suggested' !== (string) ( $booking['staff_source'] ?? '' ) ) {
			// A team member who took the booking themselves does not need telling.
			if ( 'staff' !== (string) $source ) {
				self::publish( 'staff.assigned', $booking, $rev );
			}
		} elseif ( AssignmentRules::OWNER === Assignment::mode() ) {
			self::publish( 'booking.needs_assignment', $booking, 'open:' . $rev );
		} elseif ( AssignmentRules::SHARED === Assignment::mode() ) {
			self::publish( 'booking.in_queue', $booking, 'open:' . $rev );
		}
	}

	/** New or newly confirmed booking: tell the assigned person, or tell the owner (or the team) it has nobody. */
	public static function booked( $booking ): void {
		if ( ! is_array( $booking ) || empty( $booking['id'] ) ) { return;
		}
		$fresh = ( new BookingRepository() )->find( (int) $booking['id'] );
		if ( ! is_array( $fresh ) || 'success' !== (string) ( $fresh['status'] ?? '' ) ||
			'confirmed' !== (string) ( $fresh['confirmation_status'] ?? '' ) || ! empty( $fresh['is_enquiry'] ) ) { return;
		}
		$staff  = (int) ( $fresh['staff_id'] ?? 0 );
		$source = (string) ( $fresh['staff_source'] ?? '' );
		if ( $staff > 0 && 'suggested' !== $source ) {
			self::publish( 'staff.assigned', $fresh, $staff . ':' . (string) ( $fresh['created_at'] ?? '' ) );
		} elseif ( AssignmentRules::OWNER === Assignment::mode() ) {
			self::publish( 'booking.needs_assignment', $fresh, 'open:' . (string) ( $fresh['created_at'] ?? '' ) );
		} elseif ( AssignmentRules::SHARED === Assignment::mode() ) {
			self::publish( 'booking.in_queue', $fresh, 'open:' . (string) ( $fresh['created_at'] ?? '' ) );
		}
	}

	private static function publish( string $type, array $booking, string $revision ): void {
		try {
			NotificationJournal::publish_booking( $type, $booking, $revision, array() );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( 'HVACB assignment notice failed: ' . $e->getMessage() );
			}
		}
	}
}
