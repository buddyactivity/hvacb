<?php
namespace HVACB\Payments;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * WordPress side of the pay-now placeholder (rules live in OnlineHold):
 *
 *   maybe_activate()  money has arrived  -> the placeholder becomes a real booking
 *   expire()          money has not      -> the placeholder is released, silently
 *
 * Both are compare-and-set writes through BookingRepository::transition(), so the
 * webhook, the five-minute sweep and a customer reload can all race and exactly one
 * of them wins. Both are safe to repeat.
 *
 * Shared hosting: maybe_activate() is called on every order event, so its first
 * line returns without a query unless the booking is one of the two statuses it
 * cares about. No cron interval, transient or option is added.
 */
final class OnlineActivation {

	/** @var callable|null Test seam: fn(): BookingRepository-like. */
	public static $repo_factory = null;

	/** @var callable|null Test seam: fn(array $b): bool whether the booked time is still free. */
	public static $slot_checker = null;

	/** @var callable|null Test seam: fn(array $b, callable $inside): mixed runs $inside under the slot lock. */
	public static $locker = null;

	/** @var callable|null Test seam: fn(array $b): void gives back points, plan units and rewards. */
	public static $releaser = null;

	/** @var callable|null Test seam: fn(array $b): void stops the order sweep re-reading a released order. */
	public static $link_closer = null;

	/** @var callable|null Test seam: fn(array $b, string $type, string $title, string $message): void. */
	public static $logger = null;

	/**
	 * Called by OrderReactions::reconcile() after it has mirrored the order onto the booking.
	 *
	 * @param array $booking fresh booking row
	 * @param array $o       order figures (total, paid, refunded, cancelled)
	 * @return array the booking as it is now (the same row when nothing changed)
	 */
	public static function maybe_activate( array $booking, array $o ): array {
		$status = (string) ( $booking['status'] ?? '' );
		$expired = 'failed' === $status && OnlineHold::EXPIRED === (string) ( $booking['crm_last_error'] ?? '' );
		if ( OnlineHold::STATUS !== $status && ! $expired ) {
			return $booking; // the overwhelmingly common case: no work, no query
		}
		if ( (int) ( $o['paid'] ?? 0 ) <= 0 || ! empty( $o['cancelled'] ) ) {
			return $booking;
		}

		if ( $expired && 'scheduled' === (string) ( $booking['booking_mode'] ?? '' ) ) {
			// The time was given back, so someone else may have taken it. Check and write
			// under the same staff/day lock that bookings use.
			try {
				$result = self::lock( $booking, static function () use ( $booking, $o ) {
					return self::apply( $booking, $o, self::slot_free( $booking ) );
				} );
			} catch ( \RuntimeException $e ) {
				$result = self::apply( $booking, $o, false ); // lock busy: do not risk a double booking
			}
			return is_array( $result ) ? $result : $booking;
		}
		return self::apply( $booking, $o, true );
	}

	/** Decide and write. */
	private static function apply( array $b, array $o, bool $slot_free ): array {
		$outcome = OnlineHold::activation( $b, $o, $slot_free );
		if ( OnlineHold::SKIP === $outcome ) {
			return $b;
		}
		$repo = self::repo();
		$now  = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
		if ( ! $repo->transition( $b, OnlineHold::changes( $outcome, $now ) ) ) {
			return $repo->find( (int) $b['id'] ) ?: $b; // another worker already moved it
		}
		$final = $repo->find( (int) $b['id'] ) ?: $b;

		if ( OnlineHold::REVIEW === $outcome ) {
			self::log( $final, 'online_paid_needs_review', 'Paid online, but the booking needs your decision',
				'The customer paid online after the payment hold ended, and the booked time can no longer be confirmed automatically '
				. '(it was taken, or a discount, points or plan visit that were given back at expiry had been applied). '
				. 'The payment is recorded. Reschedule the booking with the customer, or decline it and refund the payment in Orders.' );
			/**
			 * A paid online booking that staff must resolve.
			 *
			 * @param array $booking The booking, now listed under Needs approval.
			 */
			do_action( 'hvacb_online_paid_needs_review', $final );
		} else {
			self::log( $final, 'online_payment_confirmed', 'Booking confirmed by online payment',
				'Payment was received online, so this booking was confirmed without waiting for the usual acceptance step.' );
		}

		// This is the moment the booking really exists: announce it exactly as a
		// booking made any other way is announced, so emails, the CRM, the team
		// inbox and the loyalty and acceptance flows all see an ordinary new booking.
		do_action( 'hvacb_booking_created', $final );
		return $final;
	}

	/**
	 * Release an unpaid placeholder: free its slot and give back anything it spent.
	 * Nothing is emailed and nothing reaches the CRM, because the booking was never announced.
	 *
	 * @return bool true when this call released it
	 */
	public static function expire( array $b, string $reason = OnlineHold::EXPIRED ): bool {
		if ( OnlineHold::STATUS !== (string) ( $b['status'] ?? '' ) ) {
			return false;
		}
		$repo = self::repo();
		if ( ! $repo->transition( $b, OnlineHold::release_changes( $reason ) ) ) {
			return false; // paid, cancelled or released by someone else a moment ago
		}
		self::release( $b );
		self::close_link( $b );
		self::log( $b, 'online_hold_released', 'Online payment hold released',
			'The customer did not complete payment in time, so the held time was released.' );
		do_action( 'hvacb_online_hold_expired', $repo->find( (int) $b['id'] ) ?: $b, $reason );
		return true;
	}

	/** Anything a placeholder consumed, given back. Each step is independent and repeat-safe. */
	private static function release( array $b ): void {
		if ( is_callable( self::$releaser ) ) {
			call_user_func( self::$releaser, $b );
			return;
		}
		$id = (int) $b['id'];
		try {
			\HVACB\Loyalty\Services::issuer()->release_booking( $id );
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] online hold: reward release failed for booking ' . $id );
		}
		try {
			\HVACB\Plans\PlanService::reverse( $id, true );
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] online hold: plan release failed for booking ' . $id );
		}
		try {
			$points = (int) ( $b['redeemed_points'] ?? 0 );
			$user   = $points > 0 ? (int) ( new \HVACB\Growth\CustomerDirectory() )->user_id_for_email( (string) $b['customer_email'] ) : 0;
			if ( $user ) {
				$ledger = \HVACB\Loyalty\Services::ledger();
				if ( ! $ledger->has_entry( $user, 'hvacb_redeem_cancel', $id ) ) {
					$ledger->add( $user, $points, 'hvacb_redeem_cancel', $id, 'Returned: online payment not completed' );
				}
			}
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] online hold: points return failed for booking ' . $id );
		}
	}

	/**
	 * Mark the order link finished so OrderReactions' five-minute sweep stops
	 * re-reading an order that will never settle. A payment that still arrives
	 * is reconciled by FluentCart's own order events, not by that sweep.
	 */
	private static function close_link( array $b ): void {
		if ( is_callable( self::$link_closer ) ) {
			call_user_func( self::$link_closer, $b );
			return;
		}
		try {
			$store = new \HVACB\Commerce\OrderLinkStore();
			$link  = $store->primary_by_booking_id( (int) $b['id'] );
			if ( $link ) {
				$store->update( (int) $link['id'], array( 'cancel_done' => 1 ) );
			}
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] online hold: could not close order link for booking ' . (int) $b['id'] );
		}
	}

	private static function log( array $b, string $type, string $title, string $message ): void {
		if ( is_callable( self::$logger ) ) {
			call_user_func( self::$logger, $b, $type, $title, $message );
			return;
		}
		try {
			\HVACB\Automation\WorkflowEvents::log( $b, $type, $title, $message, (string) ( $b['booking_id'] ?? '' ) );
		} catch ( \Throwable $e ) {
			return; // an audit line must never undo a payment
		}
	}

	private static function repo() {
		return is_callable( self::$repo_factory ) ? call_user_func( self::$repo_factory ) : new BookingRepository();
	}

	private static function lock( array $b, callable $inside ) {
		if ( is_callable( self::$locker ) ) {
			return call_user_func( self::$locker, $b, $inside );
		}
		return \HVACB\Availability\SlotLock::with( (int) $b['staff_id'], (string) $b['appointment_date'], $inside );
	}

	/** Is the booked time still open? Same check a timed approval makes. */
	private static function slot_free( array $b ): bool {
		if ( is_callable( self::$slot_checker ) ) {
			return (bool) call_user_func( self::$slot_checker, $b );
		}
		try {
			$staff_id = (int) ( $b['staff_id'] ?? 0 );
			$start    = (string) ( $b['starts_at_utc'] ?? '' );
			if ( ! $staff_id || '' === $start || strtotime( $start . ' UTC' ) <= time() ) {
				return false;
			}
			global $wpdb;
			if ( 'active' !== (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}hvacb_staff WHERE id = %d LIMIT 1", $staff_id ) ) ) {
				return false;
			}
			$repo     = self::repo();
			$duration = \HVACB\Booking\BookingMath::duration( array_map( static function ( $line ) {
				return array( 'duration_minutes' => (int) $line['duration_minutes'], 'quantity' => (int) $line['quantity'] );
			}, $repo->items( (int) $b['id'] ) ) );
			if ( $duration < 1 ) {
				return false;
			}
			$checker = ( new \HVACB\Availability\AvailabilityService() )->excluding( (int) $b['id'] );
			$slots   = $checker->slots_by_staff( array( $staff_id ), (string) $b['appointment_date'], $duration, array( 'min_notice' => 0 ) );
			return in_array( substr( (string) $b['appointment_start_time'], 0, 5 ), array_column( $slots[ $staff_id ] ?? array(), 'time' ), true );
		} catch ( \Throwable $e ) {
			return false; // never confirm automatically when the schedule cannot be checked
		}
	}
}
