<?php
namespace HVACB\Automation;

use HVACB\Availability\AvailabilityService;
use HVACB\Booking\BookingLifecycle;
use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Booking acceptance only. No payment write, service completion or CRM stage
 * mutation. Timers recheck state; remote approvals require single-use tokens.
 * The "too near" rule for timed acceptance is the one minimum notice set under
 * Team, Booking timing.
 */
final class WorkflowBooking {
	const CRON = 'hvacb_workflow_booking_due';

	public static function register(): void {
		add_action( 'hvacb_booking_created', array( __CLASS__, 'on_created' ), 35, 1 );
		add_action( 'hvacb_booking_rescheduled', array( __CLASS__, 'on_rescheduled' ), 35, 2 );
		add_action( self::CRON, array( __CLASS__, 'due' ), 10, 3 );
	}

	public static function on_created( $b ): void {
		if ( is_array( $b ) ) { self::plan( $b );
		}
	}

	public static function on_rescheduled( $b, $prior = null ): void {
		if ( is_array( $b ) ) { self::plan( $b, true );
		}
	}

	private static function plan( array $b, bool $rescheduled = false ): void {
		if ( 'success' !== (string) ( $b['status'] ?? '' ) || ! empty( $b['is_test'] ) ||
			'requested' !== (string) ( $b['confirmation_status'] ?? '' ) ) { return;
		}
		$mode = WorkflowPolicies::booking_mode( (string) $b['booking_mode'], 'walk_in' === (string) $b['source'] );
		if ( 'timed' === $mode ) {
			$p = WorkflowPolicies::get();
			$due = time() + (int) $p['booking_delay_hours'] * HOUR_IN_SECONDS;
			$args = array( (int) $b['id'], (string) $b['booking_id'], (string) ( $b['starts_at_utc'] ?? '' ) );
			if ( ! wp_next_scheduled( self::CRON, $args ) ) { wp_schedule_single_event( $due, self::CRON, $args );
			}
		}
		// Rescheduling revokes existing email tokens before issuing replacements.
		if ( $rescheduled ) { WorkflowActionLinks::revoke( $b, 'booking_decision' );
		}
		if ( in_array( $mode, array( 'one_tap', 'timed' ), true ) ) { WorkflowActionLinks::send( $b, 'booking_decision' );
		}
	}

	public static function due( $id, $reference, $slot ): void {
		$b = ( new BookingRepository() )->find( absint( $id ) );
		if ( ! is_array( $b ) || (string) $b['booking_id'] !== (string) $reference ||
			(string) $b['starts_at_utc'] !== (string) $slot ) { return; // obsolete after reschedule
		}
		if ( ! self::eligible( $b, true ) ) {
			if ( 'success' === (string) $b['status'] && 'requested' === (string) $b['confirmation_status'] ) {
				self::activity( $b, 'booking_timed_attention', 'Booking still needs approval',
					'Timed approval was blocked: appointment too near or assigned team member unavailable. Review manually.' );
			}
			return;
		}
		$result = BookingLifecycle::confirm_for_policy( (int) $id, 0 );
		if ( ! is_wp_error( $result ) ) {
			self::activity( $b, 'booking_timed_confirmed', 'Booking automatically accepted',
				'The configured timer confirmed this eligible booking.' );
		}
	}

	/**
	 * @param bool $timer True when the automatic timer is deciding: the minimum notice (Team, Booking timing)
	 *                    applies and an enquiry is never auto-accepted. A person's one-tap decision skips both.
	 */
	private static function eligible( array $b, bool $timer = false ): bool {
		if ( 'success' !== (string) ( $b['status'] ?? '' ) || ! empty( $b['is_test'] ) ||
			'requested' !== (string) ( $b['confirmation_status'] ?? '' ) ||
			'not_started' !== (string) ( $b['fulfilment_status'] ?? '' ) ) { return false;
		}
		// A timer must not silently accept work for which the price/order is still an enquiry.
		if ( $timer && ! empty( $b['is_enquiry'] ) ) { return false;
		}
		if ( 'scheduled' !== (string) $b['booking_mode'] ) { return true;
		}
		$notice = $timer ? (int) AvailabilityService::settings()['min_notice'] * MINUTE_IN_SECONDS : 0;
		$start = (string) ( $b['starts_at_utc'] ?? '' );
		if ( '' === $start || strtotime( $start . ' UTC' ) <= time() + $notice ) { return false;
		}
		$staff_id = (int) ( $b['staff_id'] ?? 0 );
		if ( ! $staff_id ) { return false;
		}
		global $wpdb;
		$active = (string) $wpdb->get_var( $wpdb->prepare(
			"SELECT status FROM {$wpdb->prefix}hvacb_staff WHERE id = %d LIMIT 1", $staff_id
		) );
		if ( 'active' !== $active ) { return false;
		}
		// Reconfirm that the reserved time still fits the team member's current
		// schedule and is not blocked by another booking. Exclude this booking.
		try {
			$repo = new BookingRepository();
			$lines = $repo->items( (int) $b['id'] );
			$duration = \HVACB\Booking\BookingMath::duration( array_map( static function ( $line ) {
				return array( 'duration_minutes' => (int) $line['duration_minutes'], 'quantity' => (int) $line['quantity'] );
			}, $lines ) );
			if ( $duration < 1 ) { return false;
			}
			$checker = ( new AvailabilityService() )->excluding( (int) $b['id'] );
			$slots = $checker->slots_by_staff( array( $staff_id ), (string) $b['appointment_date'], $duration,
				array( 'min_notice' => 0 ) );
			$times = array_column( $slots[ $staff_id ] ?? array(), 'time' );
			return in_array( substr( (string) $b['appointment_start_time'], 0, 5 ), $times, true );
		} catch ( \Throwable $e ) {
			return false; // never auto-accept when scheduling cannot be checked
		}
	}

	/** Human one-tap decisions additionally recheck appointment and team availability. */
	public static function can_decide( array $b ): bool { return self::eligible( $b, false ); }

	private static function activity( array $b, string $kind, string $title, string $message ): void {
		WorkflowEvents::log( $b, preg_replace( '/^booking_/', '', $kind ), $title, $message,
			(string) ( $b['starts_at_utc'] ?? '' ) );
	}

}
