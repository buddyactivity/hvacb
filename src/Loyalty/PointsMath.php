<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure points arithmetic. All money in minor units; points are whole numbers. */
final class PointsMath {
	/**
	 * Points earned on an order: amount paid after discounts and plan cover,
	 * excluding added tax. Zero-value orders earn nothing.
	 *
	 * @param int $paid_minor   Amount paid.
	 * @param int $tax_minor    Tax included in that amount (excluded from earning).
	 * @param int $points_per_unit Points per whole currency unit (e.g. 1 per ₹100 = 0.01 -> use $per_units).
	 * @param int $per_units    Currency units that earn $points_per_unit (e.g. 100).
	 */
	public static function earned( $paid_minor, $tax_minor, $points_per_unit, $per_units = 1 ) {
		$base = max( 0, (int) $paid_minor - (int) $tax_minor );
		if ( $base < 1 || $points_per_unit < 1 || $per_units < 1 ) {
			return 0;
		}
		return intdiv( intdiv( $base, 100 ), (int) $per_units ) * (int) $points_per_unit;
	}

	/** Percentage earning: whole points for $percent % of the paid amount, tax excluded. */
	public static function earned_percent( $paid_minor, $tax_minor, $percent ) {
		$base = max( 0, (int) $paid_minor - (int) $tax_minor );
		if ( $base < 1 || (float) $percent <= 0 ) {
			return 0;
		}
		// Per-mille integer maths avoids float drift: percent has at most one decimal.
		return intdiv( intdiv( $base, 100 ) * (int) round( (float) $percent * 10 ), 1000 );
	}

	/**
	 * Points to take back for a refund, in proportion to the amount refunded,
	 * rounded down on each step and capped so reversals never exceed what was earned.
	 *
	 * @param int $earned          Points earned on the order.
	 * @param int $paid_minor      Total paid.
	 * @param int $refunded_minor  Total refunded so far (cumulative).
	 * @param int $already_reversed Points already reversed.
	 */
	public static function reversal( $earned, $paid_minor, $refunded_minor, $already_reversed ) {
		$earned = (int) $earned; $paid = (int) $paid_minor;
		if ( $earned < 1 || $paid < 1 ) {
			return 0;
		}
		$ref = min( (int) $refunded_minor, $paid );
		$target = ( $ref >= $paid ) ? $earned : intdiv( $earned * $ref, $paid );
		return max( 0, min( $earned, $target ) - (int) $already_reversed );
	}
}
