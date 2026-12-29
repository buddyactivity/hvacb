<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the state of one customer's entitlement. The stored balance is never a counter:
 * it is always the sum of the ledger rows. Status is worked out from dates and balance;
 * only "cancelled" is a stored decision.
 */
final class EntitlementRules {

	public static function balance( array $deltas ) {
		return (int) array_sum( array_map( 'intval', $deltas ) );
	}

	/** active | pending_start | expired | exhausted | cancelled */
	public static function status( array $e, $balance, $today ) {
		if ( 'cancelled' === ( $e['status'] ?? '' ) ) {
			return 'cancelled';
		}
		if ( empty( $e['starts_on'] ) && 'on_first_use' === ( $e['start_mode'] ?? '' ) ) {
			return $balance < 1 ? 'exhausted' : 'pending_start';
		}
		if ( ! empty( $e['starts_on'] ) && $e['starts_on'] > $today ) {
			return 'pending_start';
		}
		if ( ! empty( $e['expires_on'] ) && $e['expires_on'] < $today ) {
			return 'expired';
		}
		return $balance < 1 ? 'exhausted' : 'active';
	}

	/** May a unit be spent today? An on-first-use entitlement can be spent before it has started. */
	public static function usable( array $e, $balance, $today ) {
		$s = self::status( $e, $balance, $today );
		return 'active' === $s || ( 'pending_start' === $s && empty( $e['starts_on'] ) );
	}

	/** Dates to store when the first unit is spent on an on-first-use entitlement. */
	public static function start_on_use( array $rules, $today ) {
		return array( 'starts_on' => $today, 'expires_on' => PlanRules::expiry( $today, $rules['validity_mode'] ?? 'none', $rules['validity_value'] ?? 0 ) );
	}

	/** Does a cancelled visit give its unit back? Timestamps are Unix seconds. */
	public static function late_cancel_returns( array $rules, $visit_ts, $cancelled_ts ) {
		if ( ! empty( $rules['late_cancel_return'] ) || (int) ( $rules['late_cancel_hours'] ?? 0 ) < 1 ) {
			return true;
		}
		if ( ! $visit_ts ) {
			return true; // an immediate booking has no start time to be late for
		}
		return (int) $cancelled_ts <= (int) $visit_ts - (int) $rules['late_cancel_hours'] * 3600;
	}

	/** Units that move to a renewal at expiry. */
	public static function rollover_units( array $rules, $remaining ) {
		if ( 'rollover' !== ( $rules['unused_policy'] ?? 'expire' ) ) {
			return 0;
		}
		return max( 0, min( (int) $remaining, (int) ( $rules['rollover_cap'] ?? 0 ) ) );
	}

	/** Does a plan's `use` scope accept this product? $scope rows: ref_type (service|category|all), ref_id. */
	public static function scope_matches( array $scope, $product_id, array $category_ids ) {
		foreach ( $scope as $r ) {
			$type = $r['ref_type'] ?? '';
			$id   = (int) ( $r['ref_id'] ?? 0 );
			if ( 'all' === $type || ( 'service' === $type && $id === (int) $product_id ) || ( 'category' === $type && in_array( $id, array_map( 'intval', $category_ids ), true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** One ledger row only ever exists for each of these keys. */
	public static function key( $kind, ...$parts ) {
		return substr( $kind . ':' . implode( ':', array_map( 'strval', $parts ) ), 0, 120 );
	}
}
