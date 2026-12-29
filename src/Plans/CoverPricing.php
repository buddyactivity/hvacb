<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Turns a plan's per-line cover into per-unit order prices, so the invoice can show each covered service
 * at its own reduced price instead of one order discount spread over every line.
 *
 * Only a line whose every unit is covered, and whose cover divides evenly across its units, is priced
 * down. Anything else (a part-covered quantity, an odd split, a variation that appears twice) is left out;
 * the caller keeps that cover in the single order discount, which is always correct, just less precise.
 * Pure arithmetic: no database, no FluentCart.
 */
final class CoverPricing {

	/**
	 * @param array[] $plan_lines CoverMath::quote() lines: key (variation id), units, cover_minor
	 * @param array[] $lines      booking lines: variant_id, quantity, unit_minor, complimentary
	 * @return array{units:array<int,int>,priced_minor:int} units maps variation id to the unit price to charge
	 */
	public static function split( array $plan_lines, array $lines ): array {
		$seen = array();
		$by   = array();
		foreach ( $lines as $l ) {
			$v = (int) ( $l['variant_id'] ?? 0 );
			if ( $v < 1 ) {
				continue;
			}
			$seen[ $v ] = ( $seen[ $v ] ?? 0 ) + 1;
			$by[ $v ]   = $l;
		}
		$units  = array();
		$priced = 0;
		foreach ( $plan_lines as $p ) {
			$v     = (int) ( $p['key'] ?? 0 );
			$cover = (int) ( $p['cover_minor'] ?? 0 );
			if ( $v < 1 || $cover < 1 || 1 !== ( $seen[ $v ] ?? 0 ) ) {
				continue;
			}
			$l     = $by[ $v ];
			$qty   = (int) ( $l['quantity'] ?? 0 );
			$price = (int) ( $l['unit_minor'] ?? 0 );
			if ( ! empty( $l['complimentary'] ) || $qty < 1 || (int) ( $p['units'] ?? 0 ) !== $qty || 0 !== $cover % $qty ) {
				continue;
			}
			$per = intdiv( $cover, $qty );
			if ( $per < 1 || $per > $price ) {
				continue;
			}
			$units[ $v ] = $price - $per;
			$priced     += $per * $qty;
		}
		return array( 'units' => $units, 'priced_minor' => $priced );
	}
}
