<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: decides what HVACB must do after an order changes. The caller runs the
 * actions and records them, so repeats are harmless.
 */
final class ReactionPlanner {
	const SETTLED = 'on_settled';       // points, plan grant, receipt
	const REFUND  = 'on_refund';        // reverse points, refund notice
	const CANCEL  = 'on_cancelled';     // return plan units, reinstate reward codes
	const DECIDE  = 'needs_decision';   // ambiguous partial-refund effects

	/**
	 * @param array $o total, paid, refunded, cancelled(bool), has_pending_report(bool)
	 * @param array $done settled_done(bool), refunded_done(int minor), cancel_done(bool)
	 * @return string[]
	 */
	public static function plan( array $o, array $done ) {
		$actions = array();
		$total = (int) $o['total']; $paid = (int) $o['paid']; $ref = (int) $o['refunded'];
		$cancelled = ! empty( $o['cancelled'] );
		if ( $cancelled ) {
			if ( empty( $done['cancel_done'] ) ) { $actions[] = self::CANCEL; }
			return $actions;
		}
		if ( $ref > (int) ( $done['refunded_done'] ?? 0 ) ) {
			$actions[] = self::REFUND; // refund notice + proportional points reversal
			if ( $ref < $paid && ! empty( $o['used_plan_or_reward'] ) ) {
				$actions[] = self::DECIDE; // plan units / reward codes need a person
			}
		}
		if ( empty( $done['settled_done'] ) && SettlementRule::is_settled( $total, $paid, $ref, ! empty( $o['has_pending_report'] ) ) ) {
			$actions[] = self::SETTLED;
		}
		return array_values( array_unique( $actions ) );
	}
}
