<?php
/**
 * One definition of "settled" and of the payment state shown on All Bookings.
 * All figures are integers in minor units, read from the FluentCart order: nothing here writes money.
 *
 * @package HVACB
 */

namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class SettlementRule {

	const UNPAID        = 'unpaid';
	const PARTIAL       = 'partial';
	const PAID          = 'paid';
	const PART_REFUNDED = 'part_refunded';
	const REFUNDED      = 'refunded';

	/**
	 * Settled means net received covers the total, and nothing is waiting for review. A total of zero is
	 * settled at once (plan visits), but a cancelled order never is.
	 */
	public static function is_settled( int $total, int $paid, int $refunded, bool $has_pending_report = false, bool $cancelled = false ): bool {
		if ( $cancelled || $has_pending_report ) {
			return false;
		}
		return ( $paid - $refunded ) >= $total && ( $total > 0 || 0 === $refunded );
	}

	public static function state( int $total, int $paid, int $refunded ): string {
		if ( $refunded > 0 ) {
			return $refunded >= $paid ? self::REFUNDED : self::PART_REFUNDED;
		}
		if ( 0 === $total ) {
			return self::PAID;
		}
		if ( $paid <= 0 ) {
			return self::UNPAID;
		}
		return $paid >= $total ? self::PAID : self::PARTIAL;
	}

	public static function balance_due( int $total, int $paid, int $refunded ): int {
		return max( 0, $total - ( $paid - $refunded ) );
	}
}
