<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Earns points when an order settles and takes back a proportional share on
 * refunds. Each ledger reference is checked first, so a repeated event is harmless.
 */
final class PointsSettler {
	/** @var PointsLedger */ private $ledger;
	/** @var callable */ private $lock;

	public function __construct( PointsLedger $ledger, callable $lock = null ) {
		$this->ledger = $ledger;
		$this->lock = $lock ?: CustomerLock::runner();
	}

	/** @return int points added (0 when nothing to add or already done) */
	public function earn( $user_id, $order_id, $points ) {
		$points = (int) $points;
		if ( $points < 1 || $this->ledger->has_entry( $user_id, 'hvacb_earn', $order_id ) ) {
			return 0;
		}
		return $this->ledger->add( $user_id, $points, 'hvacb_earn', $order_id, 'Points for order #' . (int) $order_id ) ? $points : 0;
	}

	/**
	 * @param int $earned Points originally earned on this order.
	 * @param int $already_reversed Points already taken back for earlier refunds.
	 * @return int points taken back now
	 */
	public function reverse( $user_id, $order_id, $earned, $paid_minor, $refunded_minor, $already_reversed ) {
		return call_user_func( $this->lock, (int) $user_id,
			function () use ( $user_id, $order_id, $earned, $paid_minor, $refunded_minor, $already_reversed ) {
				$mirror = max( 0, (int) $already_reversed );
				$confirmed = $mirror;
				$native = method_exists( $this->ledger, 'refund_total_for_order' );
				if ( $native ) {
					$confirmed = $this->ledger->refund_total_for_order( $user_id, $order_id );
					if ( null === $confirmed || $confirmed > (int) $earned || $mirror > $confirmed ) {
						throw new \RuntimeException( 'mycred_refund_history_inconsistent' );
					}
				}
				// A previous myCred debit may have committed even if the HVACB link
				// update failed. Use native history as the starting point so the next
				// refund does not subtract points a second time.
				$baseline = max( $mirror, (int) $confirmed );
				$take = PointsMath::reversal( $earned, $paid_minor, $refunded_minor, $baseline );
				$target = $baseline + $take;
				if ( (int) $user_id < 1 || (int) $order_id < 1 ) { return 0;
				}
				if ( $take > 0 ) {
					// (ref, ref_id) uniquely identifies this order and cumulative
					// point target, without the historical 999-point cap.
					$reference = 'hvacb_refund_order_' . absint( $order_id );
					if ( ! $this->ledger->has_entry( $user_id, $reference, $target ) ) {
						if ( ! $this->ledger->subtract( $user_id, $take, $reference, $target,
							'Refund on order #' . (int) $order_id ) ) { throw new \RuntimeException( 'mycred_refund_debit_failed' );
						}
					}
					if ( ! $this->ledger->has_entry( $user_id, $reference, $target ) ) { throw new \RuntimeException( 'mycred_refund_debit_unverified' );
					}
					if ( $native ) {
						$new_total = $this->ledger->refund_total_for_order( $user_id, $order_id );
						if ( null === $new_total || $new_total < $target ) { throw new \RuntimeException( 'mycred_refund_progress_unverified' );
						}
					}
					do_action( 'hvacb_loyalty_points_reversed', (int) $user_id, $take, (int) $order_id, $target );
				}
				// Includes previously debited points not yet reflected by OrderLinkStore.
				// Caller advances points_reversed only after native ledger confirmation.
				return max( 0, $target - $mirror ); 
			}
		);
	}
}
