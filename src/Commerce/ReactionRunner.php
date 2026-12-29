<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Runs the reactions ReactionPlanner chose and returns the link-row changes to
 * save. State only moves after a handler succeeds: a handler that throws leaves
 * the state untouched, so the next event or the 5-minute sweep retries it.
 */
final class ReactionRunner {

	/**
	 * @param array $o       total, paid, refunded, cancelled, has_pending_report, used_plan_or_reward
	 * @param array $link    paid_event_fired, cancel_done, refunded_done_minor, points_reversed
	 * @param array $handlers on_settled|on_refund|on_cancelled|needs_decision => callable
	 * @return array link column => new value (empty when nothing ran)
	 */
	public static function run( array $o, array $link, array $handlers ): array {
		$actions = ReactionPlanner::plan( $o, array(
			'settled_done'  => ! empty( $link['paid_event_fired'] ),
			'refunded_done' => (int) ( $link['refunded_done_minor'] ?? 0 ),
			'cancel_done'   => ! empty( $link['cancel_done'] ),
		) );
		$changes = array();
		foreach ( $actions as $a ) {
			if ( isset( $handlers[ $a ] ) ) {
				call_user_func( $handlers[ $a ] );
			}
			if ( ReactionPlanner::SETTLED === $a ) { $changes['paid_event_fired'] = 1;
			}
			if ( ReactionPlanner::CANCEL === $a ) {  $changes['cancel_done'] = 1;
			}
			if ( ReactionPlanner::REFUND === $a ) {  $changes['refunded_done_minor'] = (int) $o['refunded'];
			}
		}
		return $changes;
	}
}
