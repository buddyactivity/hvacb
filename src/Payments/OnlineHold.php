<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure rules for the "pay now" booking: a hidden placeholder that holds the slot
 * for a few minutes, becomes a real booking when the gateway reports payment, and
 * quietly disappears if it does not. No WordPress, no database.
 *
 * Why a placeholder at all. An online store only takes an order once the money is
 * in. A booking has the extra problem that the time must stay free while the
 * customer is on the payment page, so the booking row exists from the moment they
 * press "Pay and book" but is not a booking yet: it has its own status, it is
 * invisible to staff, nothing is emailed, nothing goes to the CRM and no acceptance
 * rule runs. It still blocks the slot, because availability treats every status
 * except failed and cancelled as occupied.
 *
 * Two outcomes only:
 *   - paid     -> status success, confirmed straight away (the customer already
 *                 paid, so the owner's acceptance rules do not apply), and the
 *                 normal "booking created" announcement is made at that moment;
 *   - unpaid   -> status failed with a reason, slot / plan / points / rewards freed.
 *
 * Nothing here changes the owner's acceptance, payment or service settings.
 */
final class OnlineHold {

	/** The placeholder's status. Anything that filters on status 'success' ignores it. */
	const STATUS = 'awaiting_payment';

	/** crm_last_error reasons. Stored on a 'failed' row; CRM sync never touches a failed row. */
	const EXPIRED         = 'payment_hold_expired';
	const ORDER_CANCELLED = 'payment_order_cancelled';

	/** How long a started gateway attempt protects the placeholder from expiring. */
	const GRACE_SECONDS = 900;

	const DEFAULT_MINUTES = 10;
	const MIN_MINUTES     = 5;
	const MAX_MINUTES     = 60;

	/** Outcomes of activation(). */
	const ACTIVATE = 'activate'; // placeholder, paid in time
	const REVIVE   = 'revive';   // paid after expiry, slot still free, nothing was released that matters
	const REVIEW   = 'review';   // paid after expiry but it cannot be confirmed automatically; staff decide
	const SKIP     = 'skip';

	/** The hold length in minutes from the saved settings, always inside the allowed range. */
	public static function minutes( array $settings ): int {
		$m = (int) ( $settings['online_hold_minutes'] ?? self::DEFAULT_MINUTES );
		if ( $m < 1 ) {
			$m = self::DEFAULT_MINUTES;
		}
		return max( self::MIN_MINUTES, min( self::MAX_MINUTES, $m ) );
	}

	/**
	 * Does this booking take the pay-now route?
	 *
	 * Online only, never for staff entry (staff record payments themselves), never
	 * for an enquiry (no price, no order) and never for a recurring subscription
	 * (it has its own billing and its own gates).
	 */
	public static function applies( string $method, bool $staff_entry, bool $is_enquiry, bool $recurring ): bool {
		return PaymentRules::ONLINE === $method && ! $staff_entry && ! $is_enquiry && ! $recurring;
	}

	/** True when the hold has run out. Money already seen anywhere stops it. */
	public static function expiry_due( array $b, string $now_utc ): bool {
		if ( self::STATUS !== (string) ( $b['status'] ?? '' ) || PaymentRules::ONLINE !== (string) ( $b['payment_method'] ?? '' ) ) {
			return false;
		}
		if ( empty( $b['payment_hold_expires_at'] ) || (int) ( $b['paid_minor'] ?? 0 ) > 0 ) {
			return false;
		}
		return (string) $b['payment_hold_expires_at'] <= $now_utc;
	}

	/**
	 * What the gateway ledger says about an order whose hold has run out.
	 *
	 * @param array[] $transactions rows with status, payment_method, updated_at
	 * @return string 'paid' (money arrived, let reconciliation confirm it),
	 *                'in_flight' (a customer is mid-payment, do not cut them off),
	 *                'idle' (nothing happening, safe to release)
	 */
	public static function verdict( array $transactions, int $now_ts ): string {
		$flight = false;
		foreach ( $transactions as $t ) {
			$status = (string) ( $t['status'] ?? '' );
			if ( 'succeeded' === $status ) {
				return 'paid';
			}
			// The pending offline_payment row planted at order creation is not an attempt.
			if ( 'offline_payment' === (string) ( $t['payment_method'] ?? '' ) || ! in_array( $status, array( 'pending', 'processing', 'authorized' ), true ) ) {
				continue;
			}
			$ts = strtotime( (string) ( $t['updated_at'] ?? '' ) . ' UTC' );
			// An unreadable or future timestamp is treated as recent: holding the slot a
			// little longer is safe, cutting a payer off is not.
			if ( ! $ts || $now_ts - $ts <= self::GRACE_SECONDS ) {
				$flight = true;
			}
		}
		return $flight ? 'in_flight' : 'idle';
	}

	/**
	 * What to do when the order shows money.
	 *
	 * @param array     $b         booking row
	 * @param array     $o         order figures: paid, refunded, cancelled
	 * @param bool|null $slot_free whether the appointment is still free (only asked for an expired row)
	 */
	public static function activation( array $b, array $o, $slot_free = null ): string {
		if ( ! empty( $o['cancelled'] ) || ( (int) ( $o['paid'] ?? 0 ) - (int) ( $o['refunded'] ?? 0 ) ) <= 0 ) {
			return self::SKIP;
		}
		$status = (string) ( $b['status'] ?? '' );
		if ( self::STATUS === $status ) {
			return self::ACTIVATE; // the placeholder has held the slot the whole time
		}
		if ( 'failed' === $status && self::EXPIRED === (string) ( $b['crm_last_error'] ?? '' ) ) {
			// Expiry gave back points, plan units and reward codes, but the order total
			// still carries their discount. Confirming automatically would let the
			// customer keep the discount AND the benefit, so a person decides.
			if ( (int) ( $b['discount_minor'] ?? 0 ) > 0 ) {
				return self::REVIEW;
			}
			return $slot_free ? self::REVIVE : self::REVIEW;
		}
		return self::SKIP;
	}

	/** Column changes for each outcome. */
	public static function changes( string $outcome, string $now_utc ): array {
		if ( self::ACTIVATE === $outcome || self::REVIVE === $outcome ) {
			return array(
				'status'                  => 'success',
				'confirmation_status'     => 'confirmed',
				'confirmed_at'            => $now_utc,
				'payment_hold_expires_at' => null,
				'crm_last_error'          => null,
			);
		}
		if ( self::REVIEW === $outcome ) {
			// A real booking that waits for a person: it appears under Needs approval,
			// already paid, so staff can reschedule it, or decline it and refund.
			return array(
				'status'                  => 'success',
				'confirmation_status'     => 'requested',
				'confirmed_at'            => null,
				'payment_hold_expires_at' => null,
				'crm_last_error'          => null,
			);
		}
		return array();
	}

	/** Column changes when an unpaid placeholder is released. */
	public static function release_changes( string $reason ): array {
		return array(
			'status'          => 'failed',
			'crm_last_error'  => substr( $reason, 0, 190 ),
			'idempotency_key' => null,
		);
	}
}
