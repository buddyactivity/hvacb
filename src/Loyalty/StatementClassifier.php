<?php
/**
 * Pure rules for the customer loyalty statement: what a myCred log entry (its "ref") means to a person,
 * which view (Earned, Redeemed, Adjusted) it belongs to, and how a voucher is described. No database, no WordPress.
 *
 * @package HVACB
 */

namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class StatementClassifier {

	const EARN     = 'earn';
	const SPEND    = 'spend';
	const RETURNED = 'returned';
	const TAKEN    = 'taken_back';
	const OTHER    = 'other';

	/** ref => array( kind, plain label ). A ref starting hvacb_refund_order_ is handled separately. */
	const REFS = array(
		'hvacb_earn'                     => array( self::EARN, 'Points for a visit' ),
		'hvacb_booking_completed'        => array( self::EARN, 'Points for a visit' ),
		'hvacb_booking_milestone'        => array( self::EARN, 'Milestone bonus' ),
		'hvacb_profile_completed'        => array( self::EARN, 'Profile completed' ),
		'hvacb_account_created'          => array( self::EARN, 'Welcome bonus' ),
		'hvacb_review_feedback'          => array( self::EARN, 'Feedback shared' ),
		'hvacb_scratch'                  => array( self::EARN, 'Scratch card prize' ),
		'hvacb_manual_reward'            => array( self::EARN, 'Gift from the business' ),
		'hvacb_campaign'                 => array( self::EARN, 'Bonus reward' ),
		'hvacb_redeem'                   => array( self::SPEND, 'Spent on a booking' ),
		'hvacb_reward'                   => array( self::SPEND, 'Spent on a reward' ),
		'hvacb_redeem_cancel'            => array( self::RETURNED, 'Spent points returned' ),
		'hvacb_redeem_undo'              => array( self::RETURNED, 'Spent points returned' ),
		'hvacb_reward_undo'              => array( self::RETURNED, 'Points returned: reward not approved' ),
		'hvacb_refund'                   => array( self::TAKEN, 'Taken back after a refund' ),
		'hvacb_referral_reversal'        => array( self::TAKEN, 'Referral points taken back' ),
		'hvacb_referral_friend_reversal' => array( self::TAKEN, 'Referral points taken back' ),
		'hvacb_expire'                   => array( self::TAKEN, 'Points expired' ),
		'hvacb_manual_adjust'            => array( self::TAKEN, 'Adjustment by the business' ),
	);

	/**
	 * @return array{kind:string,label:string,view:string}
	 */
	public static function classify( string $ref, int $creds ): array {
		if ( 0 === strpos( $ref, 'hvacb_refund_order_' ) ) {
			$kind  = self::TAKEN;
			$label = 'Taken back after a refund';
		} elseif ( isset( self::REFS[ $ref ] ) ) {
			list( $kind, $label ) = self::REFS[ $ref ];
		} else {
			$kind  = self::OTHER;
			$label = ( $creds < 0 ? 'Other: points removed' : 'Other: points added' ) . ( '' !== $ref ? ' (' . $ref . ')' : '' );
		}
		return array( 'kind' => $kind, 'label' => $label, 'view' => self::view( $kind ) );
	}

	/** Which tab a kind belongs to. Anything not earned or redeemed shows in All only. */
	public static function view( string $kind ): string {
		if ( self::EARN === $kind || 'voucher_received' === $kind ) {
			return 'earned';
		}
		if ( in_array( $kind, array( self::SPEND, self::RETURNED, 'voucher_applied', 'voucher_used' ), true ) ) {
			return 'redeemed';
		}
		if ( 'waiting' === $kind ) {
			return 'waiting';
		}
		return 'adjusted';
	}

	/**
	 * "10% off (up to ₹382)" style text for a voucher's terms.
	 * $money is an optional callable( int minor ): string; without a usable one the store currency formatter is used.
	 */
	public static function describe_reward( string $type, array $data, $money = null ): string {
		$fmt = is_callable( $money ) ? $money : array( '\\HVACB\\Support\\Currency', 'show' );
		if ( 'percentage_discount' === $type ) {
			$pct = (float) ( $data['percent'] ?? 0 );
			$max = (int) ( $data['max_discount_minor'] ?? 0 );
			return rtrim( rtrim( number_format( $pct, 2, '.', '' ), '0' ), '.' ) . '% off' . ( $max > 0 ? ' (up to ' . call_user_func( $fmt, $max ) . ')' : '' );
		}
		if ( 'free_addon' === $type ) {
			return 'Free add-on service';
		}
		return call_user_func( $fmt, (int) ( $data['value_minor'] ?? 0 ) ) . ' off';
	}

	/** Voucher terms past their use-by time? Time is stored in UTC. */
	public static function expired( array $data, int $now ): bool {
		$at = (string) ( $data['expires_at'] ?? '' );
		return '' !== $at && (int) strtotime( $at . ' UTC' ) < $now;
	}
}
