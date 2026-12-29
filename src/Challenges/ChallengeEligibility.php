<?php
/**
 * Challenges: does one order count? Pure rules over a snapshot of the order's facts, no WordPress.
 *
 * Money is integer minor units. A verdict is qualified, excluded (with a reason) or review. Review is for
 * anything the facts cannot prove, such as a settlement time nobody recorded: it is never guessed.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class ChallengeEligibility {

	/**
	 * @param array $o Order facts: created_ts, is_test, is_enquiry, status (cancelled|no_show|failed|...), fulfilment
	 *                 (completed|...), completed_ts, payment_state (paid|part_paid|unpaid), settled_ts (null when unknown),
	 *                 total_minor, paid_minor, tax_minor, refunded_minor, is_plan, is_renewal, is_standalone,
	 *                 lines_minor (eligible-service value after discounts, null when not reliably known),
	 *                 refund_on_eligible_minor (null when the refund cannot be allocated to the eligible lines).
	 * @param array $r Rule: round (from ChallengeSchedule::round), min_spend_minor, count_on (completed|paid), filtered (bool), allow_zero_pay (bool).
	 * @return array{verdict:string,reason:string,net_minor:int,qualified_ts:int}
	 */
	public static function evaluate( array $o, array $r ): array {
		$out = static function ( string $verdict, string $reason, int $net = 0, int $ts = 0 ): array {
			return array( 'verdict' => $verdict, 'reason' => $reason, 'net_minor' => $net, 'qualified_ts' => $ts );
		};
		$round = $r['round'];

		foreach ( array( 'is_test' => 'test_order', 'is_enquiry' => 'enquiry', 'is_plan' => 'plan', 'is_renewal' => 'renewal', 'is_standalone' => 'standalone_order' ) as $flag => $why ) {
			if ( ! empty( $o[ $flag ] ) ) {
				return $out( 'excluded', $why );
			}
		}
		$status = (string) ( $o['status'] ?? '' );
		if ( in_array( $status, array( 'cancelled', 'declined', 'failed', 'abandoned' ), true ) ) {
			return $out( 'excluded', 'failed' === $status || 'abandoned' === $status ? 'failed' : 'cancelled' );
		}
		if ( 'no_show' === $status ) {
			return $out( 'excluded', 'no_show' );
		}
		$created = (int) ( $o['created_ts'] ?? 0 );
		if ( $created < 1 || ! ChallengeSchedule::in_intake( $created, $round ) ) {
			return $out( 'excluded', 'outside_period' );
		}
		$total = (int) ( $o['total_minor'] ?? 0 );
		$paid  = (int) ( $o['paid_minor'] ?? 0 );
		$refund = max( 0, (int) ( $o['refunded_minor'] ?? 0 ) );
		if ( $paid > 0 && $refund >= $paid ) {
			return $out( 'excluded', 'fully_refunded' );
		}
		if ( $paid < 1 && empty( $r['allow_zero_pay'] ) ) {
			return $out( 'excluded', 'zero_pay' );
		}
		$on_paid = 'paid' === (string) ( $r['count_on'] ?? 'completed' ); // counts as soon as it is paid, without waiting for completion
		if ( ! $on_paid && 'completed' !== (string) ( $o['fulfilment'] ?? '' ) ) {
			return $out( 'excluded', 'not_completed' );
		}
		if ( 'paid' !== (string) ( $o['payment_state'] ?? '' ) || $paid < $total ) {
			return $out( 'excluded', 'part_paid' === (string) ( $o['payment_state'] ?? '' ) ? 'part_paid' : 'unpaid' );
		}
		$completed = (int) ( $o['completed_ts'] ?? 0 );
		$settled   = isset( $o['settled_ts'] ) ? (int) $o['settled_ts'] : 0;
		if ( ( ! $on_paid && $completed < 1 ) || $settled < 1 ) {
			return $out( 'review', 'timestamp_unknown' ); // never use today's status as proof of a past moment.
		}
		if ( ! $on_paid && ! ChallengeSchedule::before_cutoff( $completed, $round ) ) {
			return $out( 'excluded', 'completed_after_cutoff' );
		}
		if ( ! ChallengeSchedule::before_cutoff( $settled, $round ) ) {
			return $out( 'excluded', 'settled_after_cutoff' );
		}

		// Net eligible value: the eligible service lines when a filter is on, else the paid amount before tax.
		if ( ! empty( $r['filtered'] ) ) {
			if ( ! isset( $o['lines_minor'] ) ) {
				return $out( 'review', 'allocation_unknown' );
			}
			$base = (int) $o['lines_minor'];
			if ( $refund > 0 ) {
				if ( ! isset( $o['refund_on_eligible_minor'] ) ) {
					return $out( 'review', 'allocation_unknown' ); // no invented proration.
				}
				$base -= max( 0, (int) $o['refund_on_eligible_minor'] );
			}
		} else {
			$base = $paid - max( 0, (int) ( $o['tax_minor'] ?? 0 ) ) - $refund;
		}
		$net = max( 0, $base );
		if ( $net < 1 && empty( $r['allow_zero_pay'] ) ) {
			return $out( 'excluded', 'no_eligible_value' );
		}
		if ( $net < max( 0, (int) ( $r['min_spend_minor'] ?? 0 ) ) ) {
			return $out( 'excluded', 'below_minimum' );
		}
		return $out( 'qualified', '', $net, max( $created, $completed, $settled ) );
	}

	/**
	 * Fold one customer's evaluated orders into an entry. Distinct orders only: a repeated order id counts once.
	 *
	 * @param array[] $orders Each: order_id, verdict, net_minor, qualified_ts.
	 * @return array{count:int,spend_minor:int,first_ts:int,review:bool}
	 */
	public static function entry( array $orders ): array {
		$seen = array();
		$e    = array( 'count' => 0, 'spend_minor' => 0, 'first_ts' => 0, 'review' => false );
		foreach ( $orders as $o ) {
			$id = (string) ( $o['order_id'] ?? '' );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			if ( 'review' === ( $o['verdict'] ?? '' ) ) {
				$e['review'] = true;
			}
			if ( 'qualified' !== ( $o['verdict'] ?? '' ) ) {
				continue;
			}
			++$e['count'];
			$e['spend_minor'] += (int) $o['net_minor'];
			$ts = (int) $o['qualified_ts'];
			if ( $ts > 0 && ( 0 === $e['first_ts'] || $ts < $e['first_ts'] ) ) {
				$e['first_ts'] = $ts;
			}
		}
		return $e;
	}

	/**
	 * When the customer first met BOTH thresholds (0 = no threshold on that measure), or 0 if never. Orders are
	 * taken in qualification-time order, then order id, so processing order never changes the answer.
	 *
	 * @param array[] $orders Each: order_id, verdict, net_minor, qualified_ts.
	 */
	public static function reached_ts( array $orders, int $min_count, int $min_spend_minor ): int {
		$q = array();
		foreach ( $orders as $o ) {
			if ( 'qualified' === ( $o['verdict'] ?? '' ) ) {
				$q[ (string) $o['order_id'] ] = $o; // distinct orders only.
			}
		}
		uasort( $q, static function ( $a, $b ) {
			return ( (int) $a['qualified_ts'] <=> (int) $b['qualified_ts'] ) ?: strcmp( (string) $a['order_id'], (string) $b['order_id'] );
		} );
		$count = 0;
		$spend = 0;
		foreach ( $q as $o ) {
			++$count;
			$spend += (int) $o['net_minor'];
			if ( $count >= $min_count && $spend >= $min_spend_minor ) {
				return (int) $o['qualified_ts'];
			}
		}
		return 0;
	}
}
