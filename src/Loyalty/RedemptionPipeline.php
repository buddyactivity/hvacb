<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * The single points-redemption path. Order of work:
 *   quote (pure) -> lock customer -> subtract points -> create order -> on failure give points back.
 * Refund reversal of earned points lives in PointsMath; this class only handles spending.
 */
final class RedemptionPipeline {
	/** @var PointsLedger */ private $ledger;
	/** @var callable fn(int $user_id, callable $work): mixed  runs $work under a per-customer lock */
	private $lock;

	public function __construct( PointsLedger $ledger, callable $lock ) {
		$this->ledger = $ledger;
		$this->lock   = $lock;
	}

	/**
	 * Pure quote: how many points and what discount, capped by balance and order value.
	 *
	 * @param int $requested   Points the customer wants to use.
	 * @param int $balance     Current balance.
	 * @param int $subtotal_minor Order value the discount may apply to.
	 * @param int $minor_per_point Currency value of one point, in minor units.
	 * @param int $min_points  Smallest redemption allowed (0 = none).
	 * @param int $min_balance_points Balance (in points) the customer must hold before any redemption is allowed (0 = none).
	 * @return array{points:int,discount_minor:int}
	 */
	public static function quote( $requested, $balance, $subtotal_minor, $minor_per_point, $min_points = 0, $min_balance_points = 0 ) {
		$minor_per_point = max( 1, (int) $minor_per_point );
		if ( (int) $min_balance_points > 0 && (int) $balance < (int) $min_balance_points ) {
			return array( 'points' => 0, 'discount_minor' => 0 );
		}
		$cap_by_order = intdiv( max( 0, (int) $subtotal_minor ), $minor_per_point );
		$points = max( 0, min( (int) $requested, (int) $balance, $cap_by_order ) );
		if ( $points < 1 || $points < (int) $min_points ) {
			return array( 'points' => 0, 'discount_minor' => 0 );
		}
		return array( 'points' => $points, 'discount_minor' => $points * $minor_per_point );
	}

	/**
	 * Spend points, run $create_order(discount_minor) and return its result.
	 * Points go back if order creation throws. If the give-back itself fails,
	 * the exception says so, so a person can reconcile.
	 *
	 * @param callable $create_order fn(int $discount_minor): mixed
	 * @throws \RuntimeException
	 */
	public function redeem( $user_id, $booking_id, $requested, $subtotal_minor, $minor_per_point, callable $create_order, $min_points = 0, $min_balance_points = 0 ) {
		$user_id = (int) $user_id; $booking_id = (int) $booking_id;
		return call_user_func( $this->lock, $user_id, function () use ( $user_id, $booking_id, $requested, $subtotal_minor, $minor_per_point, $create_order, $min_points, $min_balance_points ) {
			$q = self::quote( $requested, $this->ledger->balance( $user_id ), $subtotal_minor, $minor_per_point, $min_points, $min_balance_points );
			if ( 0 === $q['points'] ) {
				return call_user_func( $create_order, 0 );
			}
			if ( ! $this->ledger->subtract( $user_id, $q['points'], 'hvacb_redeem', $booking_id, 'Redeemed on booking #' . $booking_id ) ) {
				throw new \RuntimeException( 'points_subtract_failed' );
			}
			try {
				return call_user_func( $create_order, $q['discount_minor'] );
			} catch ( \Throwable $e ) {
				if ( ! $this->ledger->add( $user_id, $q['points'], 'hvacb_redeem_undo', $booking_id, 'Returned: booking #' . $booking_id . ' not created' ) ) {
					throw new \RuntimeException( 'points_return_failed', 0, $e );
				}
				throw $e;
			}
		} );
	}
}
