<?php
namespace HVACB\Loyalty;

use HVACB\Booking\BookingMath;
use HVACB\Booking\BookingRules;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\RewardApplier;
use HVACB\Growth\RewardsService;
use HVACB\Support\Currency;
use HVACB\Support\EmailVerification;

defined( 'ABSPATH' ) || exit;

/**
 * What a customer's rewards would do to ONE booking, worked out the same way the booking itself works it out:
 * points first (capped by the owner's limits and the balance), then the vouchers the customer chose on what is left.
 * The booking sheet shows these figures; BookingService recomputes everything again when the booking is placed,
 * so a stale or tampered preview can never change what is charged.
 */
final class BookingLoyalty {

	/** An identity that is allowed to see and use points: a verified email (or the signed-in owner of it). */
	public static function context( $email ): array {
		$none  = array( 'email' => '', 'verified' => false, 'user' => 0, 'contact' => 0 );
		$email = strtolower( trim( sanitize_email( (string) $email ) ) );
		if ( ! is_email( $email ) || BookingRules::is_sentinel( $email ) ) {
			return $none;
		}
		$logged   = is_user_logged_in() && 0 === strcasecmp( (string) wp_get_current_user()->user_email, $email );
		$verified = $logged || EmailVerification::is_verified( 'booking', $email );
		if ( ! $verified ) {
			return $none;
		}
		$dir     = new CustomerDirectory();
		$user    = $logged ? get_current_user_id() : (int) $dir->user_id_for_email( $email );
		$contact = $user ? (int) $dir->contact_id_for_user( $user ) : 0;
		return array( 'email' => $email, 'verified' => true, 'user' => $user, 'contact' => $contact );
	}

	/**
	 * A team member's view of a customer's rewards for a booking they are typing.
	 * Only when the owner's setting authorizes it (StaffBenefits): under
	 * "trust my team" the typed email is enough; under "customer code" this
	 * returns nothing until the customer verified (then context() already works).
	 */
	public static function staff_context( $email ): array {
		$none  = array( 'email' => '', 'verified' => false, 'user' => 0, 'contact' => 0 );
		$email = strtolower( trim( sanitize_email( (string) $email ) ) );
		if ( ! is_email( $email ) || BookingRules::is_sentinel( $email ) ) {
			return $none;
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'hvacb_manage_bookings' ) || ! current_user_can( 'hvacb_manage_rewards' ) ) {
			return $none;
		}
		if ( ! StaffBenefits::authorized( $email ) ) {
			return $none;
		}
		$dir     = new CustomerDirectory();
		$user    = (int) $dir->user_id_for_email( $email );
		$contact = $user ? (int) $dir->contact_id_for_user( $user ) : 0;
		return array( 'email' => $email, 'verified' => true, 'user' => $user, 'contact' => $contact, 'staff' => true );
	}

	/** Reward ids the browser asked for: whole numbers, no repeats, at most five. */
	public static function clean_ids( $raw ): array {
		$ids = array();
		foreach ( (array) $raw as $v ) {
			$n = absint( $v );
			if ( $n > 0 && ! in_array( $n, $ids, true ) ) { $ids[] = $n;
			}
		}
		return array_slice( $ids, 0, 5 );
	}

	/**
	 * Does this booking sell a plan (a service that grants a Service Plan)? Such a booking earns no regular points
	 * unless the owner allowed it, because the plan is itself the reward. Same rule GrowthEngine applies when the
	 * order settles, so the sheet never promises points the server will not give.
	 */
	public static function sells_plan( array $lines ): bool {
		if ( RewardsService::plan_purchase_points() || ! class_exists( '\HVACB\Plans\PlanStore' ) ) {
			return false;
		}
		foreach ( $lines as $l ) {
			if ( \HVACB\Plans\PlanStore::granted_by( (int) ( $l['product_id'] ?? 0 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array   $ctx         from context()
	 * @param array[] $lines       lines resolved from the catalogue (never browser prices)
	 * @param int     $plan_cover  minor units a Service Plan covers first (display only; the order recomputes it)
	 * @param int     $requested   points the customer typed
	 * @param int[]   $reward_ids  vouchers the customer ticked
	 *
	 * total_discount_minor is everything taken off the preview price: the plan cover plus points plus vouchers.
	 * rewards_discount_minor is points plus vouchers only; plan_cover_minor is the plan's share.
	 */
	public static function quote( array $ctx, array $lines, $plan_cover, $requested, array $reward_ids ): array {
		$code = Currency::code();
		$out  = array(
			'enabled' => false, 'verified' => ! empty( $ctx['verified'] ), 'account' => false,
			'point' => RewardsService::point_label( 1 ), 'points' => RewardsService::point_label( 2 ),
			'balance' => 0, 'balance_value_minor' => 0, 'per_point_minor' => 0,
			'earn_points' => 0,
			'prior_bookings' => null, 'visits_done' => null, 'service_visits' => array(),
			'mix' => 'one',
			'stack' => 'single',
			'redeem' => array( 'available' => false, 'points' => 0, 'discount_minor' => 0, 'max_points' => 0, 'message' => '' ),
			'vouchers' => array(), 'applied_ids' => array(),
			'plan_cover_minor' => 0, 'rewards_discount_minor' => 0,
			'voucher_discount_minor' => 0, 'total_discount_minor' => 0,
		);
		if ( ! RewardsService::enabled() || empty( $ctx['verified'] ) ) {
			return $out;
		}
		$out['enabled'] = true;

		// The booking adds the free first-booking service before it prices anything, so the preview must too.
		$has_gift = false;
		foreach ( $lines as $gl ) { if ( ! empty( $gl['complimentary'] ) ) { $has_gift = true; break; } }
		if ( ! $has_gift ) {
			$lines = FirstBookingOffer::append( $lines, (string) ( $ctx['email'] ?? '' ), new \HVACB\Catalogue\LineResolver(), false, false );
		}

		// Earlier bookings and completed services, so the sheet can say which milestone this booking reaches.
		$history = RewardPlan::history( (string) ( $ctx['email'] ?? '' ) );
		$out['prior_bookings'] = (int) $history['prior_bookings'];
		$out['visits_done']    = (int) $history['visits_done'];
		$out['service_visits'] = (object) (array) ( $history['service_visits'] ?? array() );

		$conf      = RewardsService::configuration();
		$one          = RewardsService::one_reward_only();
		$out['mix']   = $one ? 'one' : 'combine';
		$out['stack'] = RewardsService::single_voucher() ? 'single' : 'multiple';
		$dec       = pow( 10, Currency::decimals() );
		$per_point = max( 1, (int) round( (float) $conf['redeem_point_value'] * $dec ) );
		$subtotal  = BookingMath::subtotal( $lines );
		$cover     = max( 0, min( $subtotal, (int) $plan_cover ) );
		$base      = max( 0, $subtotal - $cover );
		$out['plan_cover_minor'] = $cover;
		$point_base = $conf['redemption_variations']
			? min( $base, RewardEligibility::subtotal( $lines, $conf['redemption_variations'] ) )
			: $base;
		$user      = (int) $ctx['user'];
		$contact   = (int) $ctx['contact'];
		$out['account']         = $user > 0;
		$out['per_point_minor'] = $per_point;

		// --- points ---------------------------------------------------------------
		$balance = $user ? (int) Services::ledger()->balance( $user ) : 0;
		$out['balance']             = max( 0, $balance );
		$out['balance_value_minor'] = max( 0, $balance ) * $per_point;
		// One reward only: a voucher the customer chose replaces points. The booking itself applies the same rule.
		if ( $one && $reward_ids ) { $requested = 0;
		}
		$points_discount = 0;
		if ( $user && RewardsService::balance_redeem_enabled() && RewardsService::redeem_channel_allows( ! empty( $ctx['staff'] ) ) ) {
			$pct        = (int) $conf['redeem_percentage'];
			$max_minor  = (int) round( (float) $conf['redeem_max_discount'] * $dec );
			$min_book   = (int) round( (float) $conf['redeem_min_booking_amount'] * $dec );
			$min_bal    = (int) ceil( round( (float) $conf['redeem_min_balance'] * $dec ) / $per_point );
			$cap_all    = BookingMath::redeem_cap( 1000000000, $point_base, $per_point, $pct, $max_minor, $min_book );
			$most       = RedemptionPipeline::quote( $cap_all, $balance, $point_base, $per_point, 0, $min_bal );
			$capped     = BookingMath::redeem_cap( max( 0, (int) $requested ), $point_base, $per_point, $pct, $max_minor, $min_book );
			$use        = RedemptionPipeline::quote( $capped, $balance, $point_base, $per_point, 0, $min_bal );
			$points_discount = (int) $use['discount_minor'];
			$msg = '';
			if ( $balance > 0 && $most['points'] < 1 ) {
				if ( $min_bal > 0 && $balance < $min_bal ) {
					/* translators: 1: points needed, 2: points the customer has */
					$msg = sprintf( __( 'You can use your points once you have %1$d or more. You have %2$d.', 'hvacb' ), $min_bal, $balance );
				} elseif ( $min_book > 0 && $base < $min_book ) {
					/* translators: %s: minimum booking amount */
					$msg = sprintf( __( 'Points can be used on bookings of %s or more.', 'hvacb' ), Currency::format( $min_book, $code ) );
				} else {
					$msg = __( 'Points cannot cover any part of this booking.', 'hvacb' );
				}
			}
			$out['redeem'] = array(
				'available' => $most['points'] >= 1, 'points' => (int) $use['points'], 'discount_minor' => $points_discount,
				'max_points' => (int) $most['points'], 'message' => $msg,
			);
		}

		// --- vouchers -------------------------------------------------------------
		$room  = $one ? $base : max( 0, $base - $points_discount );
		$addon = array();
		foreach ( $lines as $l ) { $addon[ (int) $l['variant_id'] ] = (int) $l['unit_minor'];
		}
		$held   = $contact ? Services::issuer()->held_for( $contact ) : array();
		$chosen = array();
		foreach ( $held as $v ) {
			$alone  = RewardApplier::apply( array( $v ), $room, $addon, $lines );
			$usable = ! empty( $alone['used_ids'] );
			$saving = (int) $alone['discount_minor'];
			foreach ( (array) $alone['free_lines'] as $f ) { $saving += (int) ( $f['value_minor'] ?? 0 );
			}
			$note = '';
			if ( ! $usable ) {
				$note = 'free_addon' === $v['type']
					? __( 'Works when that service is in your cart.', 'hvacb' )
					: __( 'Nothing left to discount on this booking.', 'hvacb' );
			}
			$on = $usable && in_array( (int) $v['id'], $reward_ids, true );
			if ( $on && ( ! RewardsService::single_voucher() || ! $chosen ) ) { $chosen[] = $v;
			} elseif ( $on ) { $on = false;
			}
			$out['vouchers'][] = array(
				'id' => (int) $v['id'], 'label' => (string) $v['label'], 'type' => (string) $v['type'],
				'usable' => $usable, 'saving_minor' => $usable ? $saving : 0, 'applied' => $on, 'note' => $note,
				'expires' => '' !== (string) ( $v['expires_at'] ?? '' ) ? gmdate( 'Y-m-d', (int) strtotime( (string) $v['expires_at'] . ' UTC' ) ) : '',
			);
		}
		$plan    = RewardApplier::apply( $chosen, $room, $addon, $lines );
		$voucher = (int) $plan['discount_minor'];
		foreach ( (array) $plan['free_lines'] as $f ) { $voucher += (int) ( $f['value_minor'] ?? 0 );
		}
		$out['applied_ids']            = array_map( 'intval', $plan['used_ids'] );
		$out['voucher_discount_minor'] = $voucher;
		$rewards_discount              = Currency::fit_discount( min( $base, $points_discount + $voucher ) );
		$out['rewards_discount_minor'] = $rewards_discount;
		$out['total_discount_minor']   = min( $subtotal, $cover + $rewards_discount );

		// --- what this booking would earn, once paid -------------------------------
		// A booking that sells a plan earns no regular points (the plan is the reward), so promise none.
		if ( self::sells_plan( $lines ) ) {
			$out['earn_points'] = 0;
			return $out;
		}
		$earn_base = max( 0, $base - $rewards_discount );
		if ( $conf['earning_variations'] ) {
			$earn_base = RewardEligibility::paid_portion( $earn_base, 0, $lines, $conf['earning_variations'] );
		}
		$out['earn_points'] = (int) RewardsService::points_for_order( $earn_base, 0 );
		return $out;
	}
}
