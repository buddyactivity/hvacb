<?php
namespace HVACB\Booking;

use HVACB\Availability\AvailabilityService;
use HVACB\Availability\SlotLock;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress shell around LifecycleRules: permission check, staff scoping,
 * the compare-and-set write and the events other modules listen to.
 * Cancelling does NOT touch Bit CRM or the order directly; listeners on
 * `hvacb_booking_cancelled` do (CRM deal to lost, order cancel/refund plan).
 */
final class BookingLifecycle {

	const MESSAGES = array(
		'invalid_lifecycle'    => 'That action is not available for this booking in its current state.',
		'enquiry_open'         => 'Price this enquiry and create the order before marking it completed.',
		'already_cancelled'    => 'This booking is already cancelled.',
		'already_completed'    => 'Completed work needs a refund or correction, not a cancellation.',
		'invalid_service_date' => 'The service date must be a valid date that is not in the future.',
		'invalid_schedule'     => 'The appointment end time is missing.',
		'visit_not_ended'      => 'A no-show can be recorded after the appointment end time.',
		'booking_changed'      => 'This booking changed. Refresh before trying again.',
		'not_found'            => 'Booking not found.',
		'not_allowed'          => 'You cannot manage this booking.',
	);

	const EVENTS = array(
		'confirm' => 'hvacb_booking_confirmed', 'begin' => 'hvacb_booking_started', 'complete' => 'hvacb_booking_completed', 'no_show' => 'hvacb_booking_no_show',
		'decline' => 'hvacb_booking_cancelled', 'cancel' => 'hvacb_booking_cancelled',
	);

	/** Manual staff/admin route: one permission check, then the shared transition. */
	public static function run( int $id, string $action, array $ctx = array() ) {
		$repo = new BookingRepository();
		$b = $repo->find( $id );
		if ( ! $b ) { return self::error( 'not_found' );
		}
		if ( ! self::may_manage( $b ) ) { return self::error( 'not_allowed' );
		}
		return self::transition_checked( $repo, $b, $action, get_current_user_id(), $ctx );
	}

	/**
	 * Trusted automation route. Authentication happens before this method:
	 * WorkflowBooking validates the single-use owner/manager link or its
	 * registered timer. Only a scheduled system confirm or a named, authorized
	 * user's confirm/decline is ever permitted.
	 */
	public static function decision_for_policy( int $id, string $action, int $actor_id = 0 ) {
		if ( ! in_array( $action, array( 'confirm', 'decline' ), true ) ) { return self::error( 'not_allowed' );
		}
		if ( 0 === $actor_id && 'confirm' !== $action ) { return self::error( 'not_allowed' );
		}
		if ( $actor_id ) {
			$actor = get_userdata( $actor_id );
			if ( ! $actor || ! user_can( $actor, 'hvacb_manage_bookings' ) ||
				in_array( 'hvacb_staff', (array) $actor->roles, true ) ) { return self::error( 'not_allowed' );
			}
		}
		$repo = new BookingRepository();
		$b = $repo->find( $id );
		if ( ! $b ) { return self::error( 'not_found' );
		}
		return self::transition_checked( $repo, $b, $action, $actor_id );
	}

	/** One authoritative lifecycle state machine, atomic write and hooks. */
	private static function transition_checked( BookingRepository $repo, array $booking, string $action, int $actor_id, array $ctx = array() ) {
		$tz = wp_timezone();
		$ctx += array(
			'now' => current_time( 'mysql', true ),
			'today' => current_time( 'Y-m-d' ),
			'local_now' => ( new \DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d H:i' ),
		);
		if ( isset( $ctx['performed_on'] ) ) { $ctx['performed_on'] = sanitize_text_field( $ctx['performed_on'] );
		}
		$rule = LifecycleRules::apply( $booking, $action, $ctx );
		if ( ! $rule['ok'] ) { return self::error( $rule['error'] );
		}
		if ( ! $repo->transition( $booking, $rule['changes'] + array( 'lifecycle_updated_by' => $actor_id ) ) ) {
			return self::error( 'booking_changed' );
		}
		$updated = $repo->find( (int) $booking['id'] );
		if ( isset( self::EVENTS[ $action ] ) ) { do_action( self::EVENTS[ $action ], $updated );
		}
		if ( in_array( $action, array( 'confirm', 'decline', 'cancel', 'no_show' ), true ) ) {
			\HVACB\Automation\WorkflowEvents::log( $updated, 'lifecycle_' . $action,
				ucfirst( str_replace( '_', ' ', $action ) ) . ' recorded',
				( $actor_id ? 'Authorized user #' . $actor_id : 'System automation' ) . ' changed the booking state to ' . $action . '.',
				(string) ( $updated['updated_at'] ?? $ctx['now'] ) );
		}
		return $updated;
	}

	/**
	 * Human attestation via a scoped, one-use secure link: only begin/complete.
	 * Never called by the timed service workflow, which records expectations.
	 */
	public static function decision_for_workflow( int $id, string $action, int $actor_id ) {
		if ( ! in_array( $action, array( 'begin', 'complete' ), true ) || ! $actor_id ) { return self::error( 'not_allowed' );
		}
		$user = get_userdata( $actor_id );
		if ( ! $user || ! user_can( $user, 'hvacb_manage_bookings' ) ) { return self::error( 'not_allowed' );
		}
		$repo = new BookingRepository();
		$b = $repo->find( $id );
		if ( ! $b ) { return self::error( 'not_found' );
		}
		if ( in_array( 'hvacb_staff', (array) $user->roles, true ) ) {
			global $wpdb;
			$staff = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE wordpress_user_id = %d AND status = 'active' LIMIT 1", $actor_id
			) );
			if ( ! $staff || $staff !== (int) $b['staff_id'] ) { return self::error( 'not_allowed' );
			}
		} elseif ( ! array_intersect( (array) $user->roles, array( 'hvacb_business_owner', 'hvacb_manager', 'administrator' ) ) ) {
			return self::error( 'not_allowed' );
		}
		return self::transition_checked( $repo, $b, $action, $actor_id );
	}

	public static function confirm_for_policy( int $id, int $actor_id = 0 ) {
		return self::decision_for_policy( $id, 'confirm', $actor_id );
	}

	public static function confirm( int $id )                { return self::run( $id, 'confirm' ); }
	public static function begin( int $id )                  { return self::run( $id, 'begin' ); }
	public static function complete( int $id, string $on = '' ) { return self::run( $id, 'complete', '' === $on ? array() : array( 'performed_on' => $on ) ); }
	public static function no_show( int $id )                { return self::run( $id, 'no_show' ); }
	public static function decline( int $id )                { return self::run( $id, 'decline' ); }
	public static function cancel( int $id )                 { return self::run( $id, 'cancel' ); }

	/**
	 * Move an unstarted appointment. The new slot is re-checked under the staff/day
	 * lock, ignoring this booking's own old block. The FluentCart order is untouched.
	 */
	public static function reschedule( int $id, string $date, string $start, int $staff_id = 0 ) {
		$repo = new BookingRepository();
		$b    = $repo->find( $id );
		if ( ! $b ) { return self::error( 'not_found' );
		}
		if ( ! self::may_manage( $b ) ) { return self::error( 'not_allowed' );
		}
		$rule = LifecycleRules::apply( $b, 'reschedule' );
		if ( ! $rule['ok'] ) { return self::error( $rule['error'] );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start ) ) {
			return new \WP_Error( 'invalid_time', __( 'Choose a valid date and time.', 'hvacb' ) );
		}
		$staff    = $staff_id ?: (int) $b['staff_id'];
		$duration = BookingMath::duration( array_map( static function ( $i ) { return array( 'duration_minutes' => $i['duration_minutes'], 'quantity' => $i['quantity'] ); }, $repo->items( $id ) ) );
		$av       = AvailabilityService::settings();
		$checker  = ( new AvailabilityService() )->excluding( $id );
		try {
			$ok = SlotLock::with( $staff, $date, function () use ( $checker, $staff, $date, $start, $duration, $av, $repo, $b ) {
				$times = array_column( $checker->slots_by_staff( array( $staff ), $date, $duration )[ $staff ] ?? array(), 'time' );
				if ( ! in_array( $start, $times, true ) ) { return false;
				}
				$window = BookingMath::window( $date, $start, $duration, wp_timezone(), $av['buffer_before'], $av['buffer_after'] );
				return $repo->transition( $b, $window + array( 'staff_id' => $staff, 'rescheduled_at' => current_time( 'mysql', true ), 'lifecycle_updated_by' => get_current_user_id() ) );
			} );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'slot_busy', __( 'This time is being reserved. Please choose another slot.', 'hvacb' ) );
		}
		if ( ! $ok ) { return new \WP_Error( 'slot_unavailable', __( 'That time is not available.', 'hvacb' ) );
		}
		$updated = $repo->find( $id );
		do_action( 'hvacb_booking_rescheduled', $updated, $b );
		\HVACB\Automation\WorkflowEvents::log( $updated, 'rescheduled', 'Appointment rescheduled',
			'User #' . get_current_user_id() . ' changed the appointment from ' . (string) $b['appointment_date'] . ' ' . (string) $b['appointment_start_time']
				. ' to ' . (string) $updated['appointment_date'] . ' ' . (string) $updated['appointment_start_time'] . '.',
			(string) $updated['rescheduled_at'] );
		return $updated;
	}

	private static function may_manage( array $b ): bool {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) ) { return false;
		}
		if ( ! in_array( 'hvacb_staff', (array) wp_get_current_user()->roles, true ) ) { return true;
		}
		global $wpdb;
		$staff = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE wordpress_user_id = %d AND status = 'active' LIMIT 1", get_current_user_id()
		) );
		return $staff && (int) $b['staff_id'] === $staff; // staff see only their own bookings
	}

	private static function error( string $code ): \WP_Error {
		return new \WP_Error( $code, self::MESSAGES[ $code ] ?? 'Action failed.' );
	}
}
