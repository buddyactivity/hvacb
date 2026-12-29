<?php
namespace HVACB\Growth;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: turns the rewards a customer holds into order effects.
 *  fixed_discount -> money off, never more than the order subtotal;
 *  free_addon     -> one extra line at full price with a 100% discount.
 * Free add-on prices come from the caller (catalogue price per variation).
 */
final class RewardApplier {
	/**
	 * @param array $held        [{id,type,value_minor,variation_id}] in issue order
	 * @param int   $subtotal    Order subtotal before rewards, minor units
	 * @param array $addon_price variation_id => catalogue price (minor)
	 * @return array{discount_minor:int,free_lines:array,used_ids:int[],skipped_ids:int[],savings:array<int,int>}
	 *         savings is voucher id => what that voucher saved (minor units), so it can be shown later.
	 */
	public static function apply( array $held, $subtotal, array $addon_price, array $lines = array() ) {
		$room = max( 0, (int) $subtotal );
		$discount = 0; $free = array(); $used = array(); $skipped = array(); $savings = array();
		foreach ( $held as $r ) {
			if ( 'free_addon' === $r['type'] ) {
				$vid = (int) $r['variation_id'];
				if ( $vid < 1 || ! isset( $addon_price[ $vid ] ) ) {
					$skipped[] = (int) $r['id'];
					continue;
				}
				$free[] = array( 'variation_id' => $vid, 'quantity' => 1, 'free' => true, 'value_minor' => (int) $addon_price[ $vid ] );
				$used[] = (int) $r['id'];
				$savings[ (int) $r['id'] ] = (int) $addon_price[ $vid ];
				continue;
			}
			$include = \HVACB\Loyalty\RewardEligibility::ids( $r['eligible_variations'] ?? array() );
			$exclude = \HVACB\Loyalty\RewardEligibility::ids( $r['excluded_variations'] ?? array() );
			// Restricted vouchers must never be applied without trusted catalogue-resolved lines.
			if ( ( $include || $exclude ) && ! $lines ) {
				$skipped[] = (int) $r['id'];
				continue;
			}
			$eligible = ( $include || $exclude )
				? min( $room, \HVACB\Loyalty\RewardEligibility::subtotal( $lines, $include, $exclude ) )
				: $room;
			if ( 'percentage_discount' === $r['type'] ) {
				$rate = max( 0, min( 100, (float) ( $r['percent'] ?? 0 ) ) );
				$take = (int) floor( $eligible * $rate / 100 );
				$max = (int) ( $r['max_discount_minor'] ?? 0 );
				// A percentage voucher must have a money cap. Missing cap fails closed.
				$take = $max > 0 ? min( $take, $max ) : 0;
			} else {
				$take = min( (int) $r['value_minor'], $eligible );
			}
			$take = min( $take, $room );
			if ( $take < 1 ) {
				$skipped[] = (int) $r['id'];
				continue;
			}
			$discount += $take;
			$room     -= $take;
			$used[]    = (int) $r['id'];
			$savings[ (int) $r['id'] ] = $take;
		}
		return array( 'discount_minor' => $discount, 'free_lines' => $free, 'used_ids' => $used, 'skipped_ids' => $skipped, 'savings' => $savings );
	}
}
