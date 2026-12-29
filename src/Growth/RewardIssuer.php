<?php
namespace HVACB\Growth;

use HVACB\Commerce\Money;
use HVACB\Loyalty\PointsLedger;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Rewards customers hold: spend points on one, receive one from a milestone,
 * get it applied to the next order, and get it back if that order is cancelled
 * or refunded. Points spending goes through the same per-customer lock and
 * undo-on-failure pattern as RedemptionPipeline.
 */
class RewardIssuer {
	/** @var PointsLedger */ private $ledger;
	/** @var RedemptionStore */ private $store;
	/** @var callable fn(int $user_id, callable $work): mixed */ private $lock;
	/** @var int currency decimals */ private $decimals;

	public function __construct( PointsLedger $ledger, RedemptionStore $store, callable $lock, $decimals = 2 ) {
		$this->ledger   = $ledger;
		$this->store    = $store;
		$this->lock     = $lock;
		$this->decimals = (int) $decimals;
	}

	/** The slug of a label ("Free wash" becomes "free-wash"). Only the fallback for an older reward that has no permanent id yet. */
	public static function key_for( $label ) {
		return sanitize_title( (string) $label );
	}

	/**
	 * Look a reward up in the configured list by its permanent id (an older reward by the slug of its label).
	 * An archived reward cannot be newly issued; rewards already issued keep their own snapshot.
	 *
	 * @return array|null
	 */
	public function reward( array $rewards, $key ) {
		foreach ( $rewards as $r ) {
			$id = (string) ( $r['id'] ?? '' );
			if ( ( '' === $id || $id !== (string) $key ) && self::key_for( $r['label'] ) !== (string) $key ) {
				continue;
			}
			if ( isset( $r['active'] ) && ! $r['active'] ) {
				return null; // archived: not offered any more
			}
			if ( 'free_addon' === $r['type'] && empty( $r['variation_id'] ) ) {
				return null; // not available until the owner picks a service
			}
			return array(
				'key' => '' !== $id ? $id : (string) $key, 'type' => $r['type'], 'label' => $r['label'], 'cost' => (int) $r['cost'],
				'value_minor' => 'fixed_discount' === $r['type'] ? Money::to_minor( (string) ( $r['value'] ?? 0 ), $this->decimals ) : 0,
				'variation_id' => (int) ( $r['variation_id'] ?? 0 ), 'valid_days' => (int) ( $r['valid_days'] ?? 0 ),
				'percent' => (float) ( $r['percent'] ?? 0 ),
				'max_discount_minor' => Money::to_minor( (string) ( $r['max_discount'] ?? 0 ), $this->decimals ),
				'eligible_variations' => \HVACB\Loyalty\RewardEligibility::ids( $r['eligible_variations'] ?? array() ),
				'excluded_variations' => \HVACB\Loyalty\RewardEligibility::ids( $r['excluded_variations'] ?? array() ),
			);
		}
		return null;
	}

	/**
	 * Customer spends points on a reward.
	 *
	 * @param bool $needs_approval Owner setting; when true the reward waits as `pending`.
	 * @return int redemption id
	 * @throws \RuntimeException not_found | not_enough_points | points_failed
	 */
	public function request( $user_id, $contact_id, array $rewards, $reward_key, $needs_approval, $request_key ) {
		return call_user_func( $this->lock, (int) $user_id, function () use ( $user_id, $contact_id, $rewards, $reward_key, $needs_approval, $request_key ) {
			$existing = $this->store->find_by_key( $request_key );
			if ( $existing ) {
				return (int) $existing['id']; // same request twice = same reward
			}
			$reward = $this->reward( $rewards, $reward_key );
			$exchangeable = false;
			foreach ( $rewards as $configured ) {
				if ( (string) ( $configured['id'] ?? '' ) === (string) $reward_key && ! empty( $configured['claimable'] ) ) {
					$exchangeable = true;
					break;
				}
			}
			// A visit, milestone or same-order complimentary service must not
			// accidentally become a points-shop reward just because it has a cost field.
			if ( ! $exchangeable || ! $reward || $reward['cost'] < 1 ) {
				throw new \RuntimeException( 'not_found' );
			}
			if ( $this->ledger->balance( $user_id ) < $reward['cost'] ) {
				throw new \RuntimeException( 'not_enough_points' );
			}
			$id = $this->store->create( $this->row( $user_id, $contact_id, $reward, $needs_approval ? RedemptionState::PENDING : RedemptionState::ISSUED, $request_key ) );
			if ( $id < 1 ) {
				throw new \RuntimeException( 'points_failed' );
			}
			if ( ! $this->ledger->subtract( $user_id, $reward['cost'], 'hvacb_reward', $id, 'Reward: ' . $reward['label'] ) ) {
				$this->store->transition( $id, $needs_approval ? RedemptionState::PENDING : RedemptionState::ISSUED, RedemptionState::VOID );
				throw new \RuntimeException( 'points_failed' );
			}
			if ( ! $needs_approval ) { do_action( 'hvacb_reward_issued', $id );
			}
			return $id;
		} );
	}

	/** A milestone gives a reward free of points. Safe to call twice for the same event. */
	public function grant( $contact_id, $user_id, array $rewards, $reward_key, $event_key ) {
		if ( $this->store->find_by_key( $event_key ) ) {
			return;
		}
		$reward = $this->reward( $rewards, $reward_key );
		if ( $reward ) {
			$id = $this->store->create( $this->row( $user_id, $contact_id, $reward, RedemptionState::ISSUED, $event_key, 0 ) );
			if ( $id > 0 ) { do_action( 'hvacb_reward_issued', $id );
			}
		}
	}

	public function approve( $id ) {
		$ok = $this->store->transition( $id, RedemptionState::PENDING, RedemptionState::ISSUED );
		if ( $ok ) { do_action( 'hvacb_reward_issued', (int) $id );
		}
		return $ok;
	}

	/**
	 * Reject a reward without ever declaring its points returned prematurely.
	 * The per-customer lock serializes the myCred reference check and credit.
	 * A recoverable state remains if the provider could not confirm the credit.
	 */
	public function reject( $id ) {
		$r = $this->store->find( (int) $id );
		if ( ! $r || (int) $r['business_id'] !== (int) get_option( 'hvacb_business_id', 1 ) ||
			'pending' !== (string) $r['status'] || (int) $r['wp_user_id'] < 1 ) { return false;
		}
		return call_user_func( $this->lock, (int) $r['wp_user_id'], function () use ( $id ) {
			$current = $this->store->find( (int) $id );
			if ( ! $current || 'pending' !== (string) $current['status'] ) { return false;
			}
			if ( ! $this->store->transition( (int) $id, RedemptionState::PENDING, RedemptionState::RETURN_PENDING ) ) { return false;
			}
			return $this->finish_point_return( (int) $id );
		} );
	}

	/** Safe to retry by an owner or the bounded recovery job, never a new debit. */
	public function retry_point_return( $id ) {
		$r = $this->store->find( (int) $id );
		if ( ! $r || (int) $r['business_id'] !== (int) get_option( 'hvacb_business_id', 1 ) ||
			! in_array( (string) $r['status'], array( RedemptionState::RETURN_PENDING, RedemptionState::RETURN_VERIFY ), true ) ||
			(int) $r['wp_user_id'] < 1 ) { return false;
		}
		return call_user_func( $this->lock, (int) $r['wp_user_id'], function () use ( $id ) {
			return $this->finish_point_return( (int) $id );
		} );
	}

	/** Caller MUST hold the customer's advisory lock. */
	private function finish_point_return( int $id ): bool {
		$r = $this->store->find( $id );
		if ( ! $r || ! in_array( (string) $r['status'], array( RedemptionState::RETURN_PENDING, RedemptionState::RETURN_VERIFY ), true ) ) { return false;
		}
		$points = (int) $r['points_cost'];
		$uid = (int) $r['wp_user_id'];
		$reference = 'hvacb_reward_undo';
		$found = $points < 1 || $this->ledger->has_entry( $uid, $reference, $id );
		if ( ! $found && RedemptionState::RETURN_PENDING === (string) $r['status'] ) {
			$added = $this->ledger->add( $uid, $points, $reference, $id, 'Reward not approved' );
			$found = $this->ledger->has_entry( $uid, $reference, $id );
			if ( $added && ! $found ) {
				// Ambiguous provider response: do not repeat a credit blindly.
				$this->store->transition( $id, RedemptionState::RETURN_PENDING, RedemptionState::RETURN_VERIFY );
			}
		}
		if ( ! $found ) { return false;
		}
		if ( ! $this->store->transition( $id, (string) $r['status'], RedemptionState::REJECTED ) ) {
			// A concurrent worker may already have finalized; never add again.
			$latest = $this->store->find( $id );
			if ( ! $latest || RedemptionState::REJECTED !== (string) $latest['status'] ) { return false;
			}
		}
		if ( $points > 0 ) { do_action( 'hvacb_reward_points_returned', $uid, $id );
		}
		do_action( 'hvacb_reward_rejected', $id );
		return true;
	}

	/**
	 * Attach held rewards to a booking being ordered.
	 * Each voucher's own saving is stored with it (applied_minor, in the single store currency) so the points ledger can show it later.
	 *
	 * @param array $addon_price variation_id => catalogue price (minor)
	 * @return array RewardApplier result for rewards that were really attached
	 */
	public function attach( $contact_id, $booking_id, $subtotal_minor, array $addon_price, array $only_ids = array(), array $lines = array() ) {
		// Only the vouchers the customer chose are used. Nothing chosen means nothing is applied.
		$held = $only_ids ? $this->held_for( $contact_id, array_map( 'intval', $only_ids ) ) : array();
		if ( \HVACB\Growth\RewardsService::single_voucher() && count( $held ) > 1 ) {
			throw new \RuntimeException( 'one_reward_per_booking' );
		}
		$plan = RewardApplier::apply( $held, $subtotal_minor, $addon_price, $lines );
		$ok   = array();
		foreach ( $plan['used_ids'] as $id ) {
			$extra  = array( 'booking_id' => (int) $booking_id );
			$saving = (int) ( $plan['savings'][ $id ] ?? 0 );
			if ( $saving > 0 ) {
				$row  = $this->store->find( $id );
				$data = $row ? json_decode( (string) $row['data'], true ) : array();
				$data = is_array( $data ) ? $data : array();
				$data['applied_minor'] = $saving;
				$extra['data'] = wp_json_encode( $data );
			}
			if ( $this->store->transition( $id, RedemptionState::ISSUED, RedemptionState::APPLIED, $extra ) ) {
				$ok[] = $id;
			}
		}
		if ( $ok !== $plan['used_ids'] ) {
			// Someone else took one meanwhile: recompute from what we really hold.
			foreach ( $ok as $id ) {
				$this->store->transition( $id, RedemptionState::APPLIED, RedemptionState::ISSUED, array( 'booking_id' => null ) );
			}
			throw new \RuntimeException( 'reward_conflict' );
		}
		return $plan;
	}

	/**
	 * Vouchers a customer holds that are free to use on a booking, oldest first.
	 *
	 * @param int[]|null $only_ids limit to these reward ids (null = all held)
	 * @return array[] id, type, value_minor, variation_id, label
	 */
	public function held_for( $contact_id, $only_ids = null ) {
		$held = array();
		foreach ( $this->store->held_by_contact( $contact_id ) as $r ) {
			$id = (int) $r['id'];
			if ( null !== $only_ids && ! in_array( $id, $only_ids, true ) ) {
				continue;
			}
			$data = json_decode( (string) $r['data'], true );
			$data = is_array( $data ) ? $data : array();
			if ( self::expired( $data ) ) {
				continue; // past its use-by time: not usable and never offered
			}
			$held[ $id ] = array(
				'id' => $id, 'type' => $r['reward_type'], 'label' => (string) $r['reward_label'],
				'value_minor' => (int) ( $data['value_minor'] ?? 0 ), 'variation_id' => (int) ( $data['variation_id'] ?? 0 ), 'expires_at' => (string) ( $data['expires_at'] ?? '' ),
				'percent' => (float) ( $data['percent'] ?? 0 ), 'max_discount_minor' => (int) ( $data['max_discount_minor'] ?? 0 ),
				'eligible_variations' => \HVACB\Loyalty\RewardEligibility::ids( $data['eligible_variations'] ?? array() ),
				'excluded_variations' => \HVACB\Loyalty\RewardEligibility::ids( $data['excluded_variations'] ?? array() ),
			);
		}
		return array_values( $held );
	}

	/** True when a voucher's use-by time has passed. The time is stored with the voucher, so editing a reward never changes one already issued. */
	public static function expired( $data ): bool {
		$at = is_array( $data ) ? (string) ( $data['expires_at'] ?? '' ) : '';
		return '' !== $at && strtotime( $at . ' UTC' ) < time();
	}

	/** Order cancelled or refunded: rewards on it are usable again. */
	public function release_booking( $booking_id ) {
		foreach ( $this->store->for_booking( $booking_id ) as $r ) {
			$this->store->transition( $r['id'], RedemptionState::APPLIED, RedemptionState::ISSUED, array( 'booking_id' => null ) );
		}
	}

	/** Order settled: rewards on it are used. */
	public function mark_used( $booking_id ) {
		foreach ( $this->store->for_booking( $booking_id ) as $r ) {
			$this->store->transition( $r['id'], RedemptionState::APPLIED, RedemptionState::USED );
		}
	}

	private function row( $user_id, $contact_id, array $reward, $status, $key, $cost = null ) {
		return array(
			'redemption_key' => $key, 'customer_id' => (int) $contact_id, 'wp_user_id' => (int) $user_id,
			'reward_type' => $reward['type'], 'reward_label' => $reward['label'],
			'points_cost' => null === $cost ? $reward['cost'] : $cost, 'status' => $status,
			'data' => wp_json_encode( array(
				'value_minor' => $reward['value_minor'], 'variation_id' => $reward['variation_id'], 'reward_key' => $reward['key'],
				'percent' => (float) ( $reward['percent'] ?? 0 ),
				'max_discount_minor' => (int) ( $reward['max_discount_minor'] ?? 0 ),
				'eligible_variations' => (array) ( $reward['eligible_variations'] ?? array() ),
				'excluded_variations' => (array) ( $reward['excluded_variations'] ?? array() ),
				'expires_at'  => ! empty( $reward['valid_days'] ) ? gmdate( 'Y-m-d H:i:s', time() + (int) $reward['valid_days'] * DAY_IN_SECONDS ) : '',
			) ),
		);
	}
}
