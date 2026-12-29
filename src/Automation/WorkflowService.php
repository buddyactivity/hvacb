<?php
namespace HVACB\Automation;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Expected/presumed service progress is an operational attention event, NOT
 * a change to fulfilment_status. Human one-tap and manual actions use the
 * existing BookingLifecycle::begin/complete writer instead.
 */
final class WorkflowService {
	const DUE = 'hvacb_service_workflow_due';
	/** How many times the team may ask for more time on one booking before the reminders stop. */
	const MAX_EXTENSIONS = 2;

	public static function register(): void {
		add_action( 'hvacb_booking_created', array( __CLASS__, 'on_booking' ), 40, 1 );
		add_action( 'hvacb_booking_confirmed', array( __CLASS__, 'on_booking' ), 40, 1 );
		add_action( 'hvacb_booking_rescheduled', array( __CLASS__, 'on_rescheduled' ), 40, 2 );
		add_action( 'hvacb_booking_started', array( __CLASS__, 'on_started' ), 40, 1 );
		add_action( 'hvacb_booking_completed', array( __CLASS__, 'on_completed' ), 40, 1 );
		add_action( self::DUE, array( __CLASS__, 'due' ), 10, 6 );
	}

	public static function on_rescheduled( $b, $previous = null ): void {
		if ( is_array( $previous ) ) {
			WorkflowActionLinks::revoke( $previous, 'service_begin' );
			WorkflowActionLinks::revoke( $previous, 'service_complete' );
		}
		self::on_booking( $b );
	}

	public static function on_started( $b ): void {
		if ( ! is_array( $b ) || ! empty( $b['is_test'] ) ) { return;
		}
		WorkflowEvents::log( $b, 'service_actual_start', 'Service start confirmed',
			'Actual service start recorded by authorized user #' . (int) ( $b['lifecycle_updated_by'] ?? 0 ) . '.',
			(string) ( $b['starts_at_utc'] ?? '' ) );
		self::record_actual_start( $b );
		// A service with no appointment end can request completion evidence
		// after a human has actually started the service.
		if ( empty( $b['ends_at_utc'] ) && 'one_tap' === WorkflowPolicies::get()['service_complete'] ) {
			WorkflowActionLinks::send( $b, 'service_complete' );
		}
	}

	public static function on_completed( $b ): void {
		if ( ! is_array( $b ) || ! empty( $b['is_test'] ) ) { return;
		}
		WorkflowEvents::log( $b, 'service_actual_completed', 'Actual service completion confirmed',
			'Completion recorded by authorized user #' . (int) ( $b['lifecycle_updated_by'] ?? 0 ) . '.',
			(string) ( $b['completed_at'] ?? '' ) );
	}

	public static function on_booking( $b ): void {
		if ( ! is_array( $b ) || 'success' !== (string) ( $b['status'] ?? '' ) ||
			'confirmed' !== (string) ( $b['confirmation_status'] ?? '' ) || ! empty( $b['is_test'] ) ||
			! empty( $b['is_enquiry'] ) ) { return;
		}
		$policy = WorkflowPolicies::get();
		$start = (string) ( $b['starts_at_utc'] ?? '' );
		$end = (string) ( $b['ends_at_utc'] ?? '' );
		if ( '' === $start || '' === $end ) {
			// Never invent start/end times for immediate unscheduled work.
			if ( in_array( $policy['service_start'], array( 'automatic', 'timed' ), true ) ||
				in_array( $policy['service_complete'], array( 'automatic', 'timed' ), true ) ) {
				WorkflowEvents::log( $b, 'service_unscheduled', 'Actual service progress needs confirmation',
					'This booking has no scheduled service window, so automatic time-based progress cannot be inferred.' );
			}
			if ( 'one_tap' === $policy['service_start'] && 'not_started' === (string) $b['fulfilment_status'] ) {
				WorkflowActionLinks::send( $b, 'service_begin' );
			}
			return;
		}
		// Only the start prompt is scheduled from the booked time. The completion prompt is scheduled when the service ACTUALLY starts (record_actual_start).
		foreach ( array( 'start' ) as $kind ) {
			$key = 'start' === $kind ? 'service_start' : 'service_complete';
			$mode = (string) $policy[ $key ];
			if ( 'manual' === $mode ) { continue;
			}
			$delay = 'timed' === $mode ? (int) $policy[ $key . '_delay_minutes' ] : 0;
			$moment = strtotime( ( 'start' === $kind ? $start : $end ) . ' UTC' );
			if ( ! $moment ) { continue;
			}
			$due = max( time() + 60, $moment + $delay * MINUTE_IN_SECONDS );
			$args = array( (int) $b['id'], (string) $b['booking_id'], $start, $end, $kind, $mode );
			if ( ! wp_next_scheduled( self::DUE, $args ) ) { wp_schedule_single_event( $due, self::DUE, $args );
			}
		}
	}

	/** Remember when the service really started, then schedule its completion prompt from that moment. */
	private static function record_actual_start( array $b ): void {
		$repo  = new BookingRepository();
		$fresh = $repo->find( (int) ( $b['id'] ?? 0 ) );
		if ( ! is_array( $fresh ) ) { return;
		}
		$started = (string) ( $fresh['started_at'] ?? '' );
		if ( '' === $started || '0000-00-00 00:00:00' === $started ) {
			$started = current_time( 'mysql', true );
			$repo->update( (int) $fresh['id'], array( 'started_at' => $started ) );
		}
		self::schedule_completion( $fresh, $started );
	}

	/**
	 * Completion prompt = actual start + the booked service length (+ the configured delay). The booked times themselves are
	 * never changed. One event per booking: an identical one that is already scheduled is not added again.
	 */
	public static function schedule_completion( array $b, string $started_utc ): void {
		$policy = WorkflowPolicies::get();
		$mode   = (string) $policy['service_complete'];
		if ( ! in_array( $mode, array( 'automatic', 'one_tap', 'timed' ), true ) ) { return;
		}
		$start = (string) ( $b['starts_at_utc'] ?? '' );
		$end   = (string) ( $b['ends_at_utc'] ?? '' );
		if ( '' === $start || '' === $end ) { return; // no booked window: the one-tap link is sent when the service starts (on_started)
		}
		$length = strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' );
		$t0     = strtotime( $started_utc . ' UTC' );
		if ( $length < 60 || ! $t0 ) { return;
		}
		$delay = 'timed' === $mode ? (int) $policy['service_complete_delay_minutes'] : 0;
		$due   = max( time() + 60, $t0 + $length + $delay * MINUTE_IN_SECONDS );
		$args  = array( (int) $b['id'], (string) $b['booking_id'], $start, $end, 'complete', $mode );
		if ( ! wp_next_scheduled( self::DUE, $args ) ) { wp_schedule_single_event( $due, self::DUE, $args );
		}
	}

	/** How many times the team has asked for more time on this booking. */
	public static function extensions( int $booking_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_booking_activity WHERE booking_id = %d AND event_type = %s",
			$booking_id,
			'booking_service_extended'
		) );
	}

	/**
	 * "Need more time" on the completion prompt: ask again after the chosen number of minutes. Allowed only while the work is in
	 * progress and at most MAX_EXTENSIONS times per booking. The booked times, prices, orders and payments are never changed.
	 *
	 * @return string|\WP_Error The message to show the person.
	 */
	public static function extend( array $b, int $minutes, int $user_id ) {
		if ( ! in_array( $minutes, array( 15, 30, 60 ), true ) ) {
			return new \WP_Error( 'hvacb_bad_minutes', __( 'Choose 15, 30 or 60 minutes.', 'hvacb' ) );
		}
		if ( 'in_progress' !== (string) ( $b['fulfilment_status'] ?? '' ) ) {
			return new \WP_Error( 'hvacb_not_in_progress', __( 'This job is not in progress, so there is nothing to extend.', 'hvacb' ) );
		}
		$done = self::extensions( (int) $b['id'] );
		if ( $done >= self::MAX_EXTENSIONS ) {
			return new \WP_Error( 'hvacb_extension_limit', __( 'More time has already been requested twice. Please finish the job from the booking page when it is done.', 'hvacb' ) );
		}
		$args = array( (int) $b['id'], (string) $b['booking_id'], (string) ( $b['starts_at_utc'] ?? '' ), (string) ( $b['ends_at_utc'] ?? '' ), 'complete', 'one_tap' );
		wp_clear_scheduled_hook( self::DUE, $args );
		wp_schedule_single_event( time() + $minutes * MINUTE_IN_SECONDS, self::DUE, $args );
		$u = $user_id ? get_userdata( $user_id ) : false;
		WorkflowEvents::log(
			$b,
			'service_extended',
			__( 'More time requested', 'hvacb' ),
			sprintf( /* translators: 1: person, 2: minutes */ __( '%1$s asked for %2$d more minutes. The team will be asked again then.', 'hvacb' ), $u ? $u->display_name : __( 'The team', 'hvacb' ), $minutes ),
			'extend:' . ( $done + 1 )
		);
		return sprintf( /* translators: %d: minutes */ __( 'Thank you. We will check again in %d minutes.', 'hvacb' ), $minutes );
	}
	public static function due( $id, $ref, $start, $end, $kind, $mode ): void {
		if ( ! in_array( $kind, array( 'start', 'complete' ), true ) ) { return;
		}
		$b = ( new BookingRepository() )->find( absint( $id ) );
		if ( ! is_array( $b ) || 'success' !== (string) $b['status'] ||
			'confirmed' !== (string) $b['confirmation_status'] || ! empty( $b['is_enquiry'] ) ||
			! empty( $b['is_test'] ) || (string) $b['booking_id'] !== (string) $ref ||
			(string) ( $b['starts_at_utc'] ?? '' ) !== (string) $start ||
			(string) ( $b['ends_at_utc'] ?? '' ) !== (string) $end ) { return;
		}
		$state = (string) $b['fulfilment_status'];
		if ( 'completed' === $state || 'no_show' === $state ) { return;
		}
		if ( 'start' === $kind && 'not_started' !== $state ) { return;
		}
		if ( 'complete' === $kind ) {
			// Nothing to finish unless the work really started.
			if ( 'in_progress' !== $state ) { return;
			}
			// An event scheduled from the booked end can fire before actual start + duration: push it to the right moment.
			$started = (string) ( $b['started_at'] ?? '' );
			if ( '' !== $started && '0000-00-00 00:00:00' !== $started ) {
				$length = strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' );
				$delay  = 'timed' === $mode ? (int) WorkflowPolicies::get()['service_complete_delay_minutes'] : 0;
				$due_at = strtotime( $started . ' UTC' ) + max( 0, $length ) + $delay * MINUTE_IN_SECONDS;
				if ( time() + 60 < $due_at ) {
					$args = array( absint( $id ), (string) $ref, (string) $start, (string) $end, (string) $kind, (string) $mode );
					if ( ! wp_next_scheduled( self::DUE, $args ) ) { wp_schedule_single_event( $due_at, self::DUE, $args );
					}
					return;
				}
			}
		}
		// Use the mode captured when this booking action was scheduled.
		// A later settings edit never silently changes an existing event.
		if ( ! in_array( $mode, array( 'automatic', 'one_tap', 'timed' ), true ) ) { return;
		}
		$suffix = (string) $start . ':' . $end;
		if ( 'one_tap' === $mode ) {
			WorkflowActionLinks::send( $b, 'start' === $kind ? 'service_begin' : 'service_complete' );
			WorkflowEvents::log( $b, 'service_' . $kind . '_confirmation_requested', 'Service confirmation requested',
				'The team was asked to confirm whether the service actually ' . ( 'start' === $kind ? 'started' : 'finished' ) . '.',
				$suffix );
			return;
		}
		// Time alone is not evidence of performance; use audit/attention only.
		$title = 'start' === $kind ? 'Service expected to have started' : 'Service presumed finished — verify';
		$message = 'start' === $kind
			? 'The scheduled start time has passed; the actual start is not yet confirmed.'
			: 'The expected finish time (actual start plus the booked length and any configured delay) has passed. Confirm actual completion before marking work done.';
		WorkflowEvents::log( $b, 'service_' . $kind . '_expected', $title, $message, $suffix );
	}
}
