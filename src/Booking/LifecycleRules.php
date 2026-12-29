<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure booking state machine. No WordPress, no database: given a booking row
 * and an action, returns the column changes or an error code. Reason: the
 * rules are the part most worth testing, and BookingLifecycle (the WP shell)
 * only adds permission checks, the atomic update and the events.
 *
 * Columns used: status (success|cancelled), confirmation_status
 * (requested|confirmed|declined), fulfilment_status (not_started|in_progress|
 * completed|no_show), booking_mode (immediate|scheduled), is_test.
 */
final class LifecycleRules {

	/** @return array{ok:bool,changes?:array,error?:string} */
	public static function apply( array $b, string $action, array $ctx = array() ): array {
		$status  = (string) ( $b['status'] ?? '' );
		$confirm = (string) ( $b['confirmation_status'] ?? '' );
		$fulfil  = (string) ( $b['fulfilment_status'] ?? '' );
		$mode    = (string) ( $b['booking_mode'] ?? 'immediate' );
		$now     = (string) ( $ctx['now'] ?? '' );
		$today   = (string) ( $ctx['today'] ?? '' );

		if ( 'success' !== $status || ! empty( $b['is_test'] ) ) {
			if ( 'cancel' === $action && 'cancelled' === $status ) { return self::fail( 'already_cancelled' );
			}
			return self::fail( 'invalid_lifecycle' );
		}

		switch ( $action ) {
			case 'confirm':
				if ( 'requested' !== $confirm ) { return self::fail( 'invalid_lifecycle' );
				}
				return self::ok( array( 'confirmation_status' => 'confirmed', 'confirmed_at' => $now ) );

			case 'begin':
				// Enquiries may be accepted for inspection, but repair work cannot start before authorization.
				if ( ! empty( $b['is_enquiry'] ) ) { return self::fail( 'enquiry_open' );
				}
				if ( 'confirmed' !== $confirm || 'not_started' !== $fulfil ) { return self::fail( 'invalid_lifecycle' );
				}
				return self::ok( array( 'fulfilment_status' => 'in_progress' ) );

			case 'complete':
				if ( ! empty( $b['is_enquiry'] ) ) { return self::fail( 'enquiry_open' );
				}
				if ( 'confirmed' !== $confirm || ! in_array( $fulfil, array( 'not_started', 'in_progress' ), true ) ) { return self::fail( 'invalid_lifecycle' );
				}
				$on = (string) ( $ctx['performed_on'] ?? '' );
				if ( '' === $on ) {
					// Work done before the booked day is dated today, never in the future.
					$on = ( 'scheduled' === $mode && ! empty( $b['appointment_date'] ) ) ? min( (string) $b['appointment_date'], $today ) : $today;
				}
				if ( ! self::valid_date( $on ) || $on > $today ) { return self::fail( 'invalid_service_date' );
				}
				return self::ok( array( 'fulfilment_status' => 'completed', 'completed_at' => $now, 'performed_on' => $on ) );

			case 'no_show':
				if ( 'scheduled' !== $mode || 'confirmed' !== $confirm || 'not_started' !== $fulfil ) { return self::fail( 'invalid_lifecycle' );
				}
				if ( empty( $b['appointment_date'] ) || empty( $b['appointment_end_time'] ) ) { return self::fail( 'invalid_schedule' );
				}
				$ended = $b['appointment_date'] . ' ' . substr( (string) $b['appointment_end_time'], 0, 5 );
				if ( $ended > (string) ( $ctx['local_now'] ?? '' ) ) { return self::fail( 'visit_not_ended' );
				}
				return self::ok( array( 'fulfilment_status' => 'no_show', 'no_show_at' => $now ) );

			case 'reschedule':
				if ( 'scheduled' !== $mode || ! in_array( $confirm, array( 'requested', 'confirmed' ), true ) || 'not_started' !== $fulfil ) { return self::fail( 'invalid_lifecycle' );
				}
				return self::ok( array() ); // the shell supplies the new slot after re-checking availability

			case 'decline':
				if ( 'requested' !== $confirm || 'not_started' !== $fulfil ) { return self::fail( 'invalid_lifecycle' );
				}
				return self::ok( array( 'status' => 'cancelled', 'confirmation_status' => 'declined', 'cancelled_at' => $now ) );

			case 'cancel':
				if ( 'completed' === $fulfil ) { return self::fail( 'already_completed' ); // needs a refund/correction, not a cancel
				}
				return self::ok( array( 'status' => 'cancelled', 'cancelled_at' => $now ) );
		}
		return self::fail( 'unknown_action' );
	}

	/** Actions the screen may offer for this booking right now (same rules as apply()). */
	public static function available( array $b, array $ctx ): array {
		$out = array();
		foreach ( array( 'confirm', 'begin', 'complete', 'no_show', 'reschedule', 'decline', 'cancel' ) as $a ) {
			if ( self::apply( $b, $a, $ctx )['ok'] ) { $out[] = $a;
			}
		}
		// A request awaiting approval offers Decline instead of a plain Cancel.
		if ( in_array( 'decline', $out, true ) ) { $out = array_values( array_diff( $out, array( 'cancel' ) ) );
		}
		return $out;
	}

	private static function valid_date( string $d ): bool {
		$p = \DateTimeImmutable::createFromFormat( '!Y-m-d', $d );
		return $p && $p->format( 'Y-m-d' ) === $d;
	}
	private static function ok( array $changes ): array { return array( 'ok' => true, 'changes' => $changes ); }
	private static function fail( string $code ): array { return array( 'ok' => false, 'error' => $code ); }
}
