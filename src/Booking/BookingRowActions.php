<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: which actions the All Bookings list offers on a booking row. One primary action (the next thing the
 * team has to do) and a menu of the rest. It only chooses; every action is carried out by the existing
 * handlers (BookingActions, BookingLifecycle, PaymentReview), which do their own permission, scope and
 * nonce checks. Same priority order as NextStep, so the list never suggests what the booking page does not.
 * The menu never repeats "Open booking": the whole row already opens it, and a row with nothing else to do
 * shows no menu at all.
 *
 * Action shape: key, type (post | assign | review | link), do (BookingActions action), danger (bool),
 * anchor (booking-page section for link actions), amount (minor units, for the collect link).
 *
 * $ctx: manager (owner or manager, not a team member), shared (team member on the shared queue),
 *       payments (may review and record payments), today (local Y-m-d).
 */
final class BookingRowActions {

	/** @param array|null|false $quote @param array|null|false $link @return array{primary:?array,menu:array,sub:string} */
	public static function for_booking( array $b, $quote, $link, array $ctx ): array {
		$manager  = ! empty( $ctx['manager'] );
		$payments = ! empty( $ctx['payments'] );
		$today    = (string) ( $ctx['today'] ?? '' );
		$enquiry  = ! empty( $b['is_enquiry'] );
		$status   = (string) ( $b['status'] ?? '' );
		$conf     = (string) ( $b['confirmation_status'] ?? '' );
		$fulfil   = (string) ( $b['fulfilment_status'] ?? '' );
		$due      = max( 0, (int) ( $b['total_minor'] ?? 0 ) - (int) ( $b['paid_minor'] ?? 0 ) );
		$primary  = null;
		$menu     = array();
		$sub      = '';

		if ( 'success' !== $status || 'declined' === $conf ) {
			return array( 'primary' => null, 'menu' => array(), 'sub' => '' );
		}
		if ( 'no_show' === $fulfil ) {
			return array( 'primary' => null, 'menu' => array(), 'sub' => '' );
		}

		$key  = NextStep::key( $b, $quote, $link );
		$not_started = 'not_started' === $fulfil;
		$assigned    = ! empty( $b['staff_id'] ) && 'suggested' !== (string) ( $b['staff_source'] ?? '' );

		if ( 'recheck' === $key ) {
			$primary = self::link( 'recheck', '#hvacb-work' );
		} elseif ( 'verify_payment' === $key && $payments ) {
			$primary = array( 'key' => 'review', 'type' => 'review', 'do' => 'payment_accept', 'danger' => false, 'anchor' => '', 'amount' => 0 );
		} elseif ( 'prepare_quote' === $key ) {
			$primary = self::link( 'prepare_quote', '#hvacb-quotation' );
		} elseif ( 'convert_quote' === $key ) {
			$primary = self::link( 'create_order', '#hvacb-quotation' );
		} elseif ( 'await_quote' === $key ) {
			$sub = 'await_quote';
		} elseif ( $enquiry ) {
			$primary = self::link( 'prepare_quote', '#hvacb-quotation' );
		} elseif ( 'requested' === $conf ) {
			$primary = self::post( 'confirm', 'confirm' );
		} elseif ( 'in_progress' === $fulfil ) {
			$primary = self::post( 'complete', 'complete' );
		} elseif ( 'completed' === $fulfil ) {
			if ( $due > 0 && $payments ) {
				$primary = array_merge( self::link( 'collect', '#hvacb-payment' ), array( 'amount' => $due ) );
			}
		} elseif ( $not_started && ! $assigned ) {
			if ( $manager ) {
				$primary = array( 'key' => 'assign', 'type' => 'assign', 'do' => 'assign', 'danger' => false, 'anchor' => '', 'amount' => 0 );
			} elseif ( ! empty( $ctx['shared'] ) ) {
				$primary = self::post( 'take', 'take' );
			}
		} elseif ( $not_started ) {
			$primary = self::post( 'begin', 'begin' );
		}

		$primary_key = $primary ? $primary['key'] : '';
		if ( ! $enquiry && $manager ) {
			if ( 'requested' === $conf && 'assign' !== $primary_key ) {
				$menu[] = array( 'key' => 'assign', 'type' => 'assign', 'do' => 'assign', 'danger' => false, 'anchor' => '', 'amount' => 0 );
			}
			if ( $not_started && $assigned && 'requested' !== $conf ) {
				$menu[] = array( 'key' => 'change_staff', 'type' => 'assign', 'do' => 'assign', 'danger' => false, 'anchor' => '', 'amount' => 0 );
			}
			if ( $due > 0 && $payments && 'collect' !== $primary_key && 'completed' !== $fulfil && 'requested' !== $conf ) {
				$menu[] = array_merge( self::link( 'record_payment', '#hvacb-payment' ), array( 'amount' => $due ) );
			}
			if ( $not_started ) {
				$menu[] = self::link( 'reschedule', '#hvacb-service' );
			}
			if ( 'requested' === $conf ) {
				$menu[] = self::post( 'decline', 'decline', true );
			} elseif ( $not_started ) {
				$menu[] = self::post( 'cancel', 'cancel', true );
				if ( '' !== $today && ! empty( $b['appointment_date'] ) && (string) $b['appointment_date'] <= $today ) {
					$menu[] = self::post( 'no_show', 'no_show', true );
				}
			}
		}
		return array( 'primary' => $primary, 'menu' => $menu, 'sub' => $sub );
	}

	private static function post( string $key, string $do, bool $danger = false ): array {
		return array( 'key' => $key, 'type' => 'post', 'do' => $do, 'danger' => $danger, 'anchor' => '', 'amount' => 0 );
	}

	private static function link( string $key, string $anchor ): array {
		return array( 'key' => $key, 'type' => 'link', 'do' => '', 'danger' => false, 'anchor' => $anchor, 'amount' => 0 );
	}
}
