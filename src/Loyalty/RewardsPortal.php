<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: what the customer sees about their points activity and the rewards they hold. Never exposes internal notes or codes of unusable rewards. */
final class RewardsPortal {

	const ACTIVITY = array(
		'hvacb_earn'              => 'Points for a visit',
		'hvacb_booking_completed' => 'Points for a visit',
		'hvacb_booking_milestone' => 'Milestone bonus',
		'hvacb_account_created'   => 'Welcome bonus',
		'hvacb_profile_completed' => 'Profile completed',
		'hvacb_review_feedback'   => 'Feedback shared',
		'hvacb_refund'            => 'Taken back after a refund',
		'hvacb_expire'            => 'Expired after no activity',
		'hvacb_redeem'            => 'Used on a booking',
		'hvacb_redeem_undo'       => 'Returned: the booking was not made',
		'hvacb_reward'            => 'Claimed a reward',
		'hvacb_reward_undo'       => 'Returned: reward not approved',
		'hvacb_scratch'           => 'Scratch card prize',
		'hvacb_campaign'          => 'Bonus reward',
	);

	const STATUS = array(
		'pending'  => array( 'Waiting for approval', false ),
		'issued'   => array( 'Ready for your next booking', true ),
		'applied'  => array( 'Applied to a booking', true ),
		'used'     => array( 'Used', false ),
		'rejected' => array( 'Not approved. Your points were returned', false ),
		'return_pending' => array( 'Not approved. Points return pending', false ),
		'return_verify' => array( 'Not approved. Points return is being verified', false ),
	);

	/** @param array $log ref, creds, time (unix) @return array|null label, delta, when */
	public static function activity( array $log, string $when ): ?array {
		$ref = (string) ( $log['ref'] ?? '' );
		if ( 0 !== strpos( $ref, 'hvacb_' ) || 0 === (int) ( $log['creds'] ?? 0 ) ) {
			return null;
		}
		$label = 0 === strpos( $ref, 'hvacb_refund_order_' )
			? 'Taken back after a refund'
			: ( self::ACTIVITY[ $ref ] ?? ( 0 === strpos( $ref, 'hvacb_milestone' ) ? 'Milestone bonus' : 'Points update' ) );
		return array( 'label' => $label, 'delta' => (int) $log['creds'], 'when' => $when );
	}

	/** @param array $r reward_label, points_cost, status, redemption_code, data @return array|null label, cost, status, hint, code */
	public static function reward_card( array $r ): ?array {
		$status = (string) ( $r['status'] ?? '' );
		$data   = json_decode( (string) ( $r['data'] ?? '' ), true );
		$exp    = is_array( $data ) ? (string) ( $data['expires_at'] ?? '' ) : '';
		$gone   = 'issued' === $status && '' !== $exp && strtotime( $exp . ' UTC' ) < time();
		if ( ! isset( self::STATUS[ $status ] ) ) {
			return null; // void and unknown states are never shown
		}
		return array(
			'label' => (string) $r['reward_label'], 'cost' => (int) $r['points_cost'], 'status' => $status,
			'hint'  => $gone ? 'Expired' : self::STATUS[ $status ][0] . ( 'issued' === $status && '' !== $exp ? ' (use by ' . gmdate( 'j M Y', (int) strtotime( $exp . ' UTC' ) ) . ')' : '' ),
			'code'  => ! $gone && self::STATUS[ $status ][1] ? (string) $r['redemption_code'] : '',
		);
	}
}
