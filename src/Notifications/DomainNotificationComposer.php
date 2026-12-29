<?php
namespace HVACB\Notifications;

use HVACB\Growth\RedemptionStore;
use HVACB\Plans\EntitlementStore;
use HVACB\Plans\VisitStore;

defined( 'ABSPATH' ) || exit;

/** One source-checked IN-APP customer composer. Never stages Web Push. */
final class DomainNotificationComposer {
	public static function preview( int $uid, string $topic, int $id ): array {
		if ( ! DomainNotificationJournal::authorized( $uid, $topic, $id ) ) {
			return array( 'valid' => false, 'reason' => 'unauthorized' );
		}
		$title = __( 'Account updates', 'hvacb' );
		$body = __( 'See the latest details in your private account.', 'hvacb' );
		if ( 'points' === $topic ) {
			$title = __( 'Your points activity', 'hvacb' );
			$body = __( 'Earned, spent and returned points are grouped in one history.', 'hvacb' );
		} elseif ( 'reward' === $topic ) {
			$r = ( new RedemptionStore() )->find( $id );
			if ( ! $r || (int) $r['wp_user_id'] !== $uid ) { return array( 'valid' => false );
			}
			$status = (string) $r['status'];
			$titles = array(
				'pending' => 'Reward awaiting approval',
				'issued' => 'Reward available',
				'applied' => 'Reward attached to a booking',
				'used' => 'Reward redeemed',
				'rejected' => 'Reward request not approved',
				'return_pending' => 'Points return pending',
				'return_verify' => 'Points return being verified',
			);
			if ( ! isset( $titles[ $status ] ) ) { return array( 'valid' => false );
			}
			$title = __( $titles[ $status ], 'hvacb' );
			$body = __( 'Open Rewards for the verified current status.', 'hvacb' );
		} elseif ( 'referral' === $topic ) {
			global $wpdb;
			$status = (string) $wpdb->get_var( $wpdb->prepare(
				"SELECT status FROM {$wpdb->prefix}hvacb_referral_attributions
				 WHERE id=%d AND referrer_user_id=%d",
				$id, $uid
			) );
			$title = __( 'Your referral update', 'hvacb' );
			$body = 'qualified' === $status
				? __( 'A friend you referred completed a qualifying booking. Open Rewards to view your benefits.', 'hvacb' )
				: __( 'A referral qualified earlier. Its current reward status may have changed; check Rewards for details.', 'hvacb' );
		} elseif ( 'plan' === $topic ) {
			$e = EntitlementStore::find( $id );
			if ( ! $e || (int) $e['wp_user_id'] !== $uid ) { return array( 'valid' => false );
			}
			$status = (string) $e['status'];
			$titles = array( 'active' => 'Service plan update',
				'expired' => 'Service plan expired', 'cancelled' => 'Service plan cancelled' );
			if ( ! isset( $titles[ $status ] ) ) { return array( 'valid' => false );
			}
			$title = __( $titles[ $status ], 'hvacb' );
			$body = __( 'Open your plan for its current details.', 'hvacb' );
		} elseif ( 'visit' === $topic ) {
			$slot = VisitStore::find( $id );
			$e = $slot ? EntitlementStore::find( (int) $slot['entitlement_id'] ) : null;
			if ( ! $e || (int) $e['wp_user_id'] !== $uid ) { return array( 'valid' => false );
			}
			$due = in_array( (string) $slot['status'], array( 'due', 'missed' ), true );
			$title = $due ? __( 'A plan visit needs attention', 'hvacb' )
				: __( 'Scheduled visit update', 'hvacb' );
			$body = __( 'Open your service plan to see the current visit status.', 'hvacb' );
		} else {
			return array( 'valid' => false );
		}
		return array( 'valid' => true, 'title' => $title, 'body' => $body,
			'group_key' => $topic . ':' . $id,
			'external_eligible' => false, 'reason' => 'in_app_source_checked' );
	}

	/** Describe immutable history, not the present status of the reward. */
	public static function history_title( string $type ): string {
		$names = array(
			'reward.unlocked' => 'Reward issued', 'reward.redeemed' => 'Reward redeemed',
			'reward.rejected' => 'Reward request rejected',
			'referral.qualified' => 'Referral qualified',
			'loyalty.points_posted' => 'Points credited',
			'loyalty.points_spent' => 'Points spent',
			'loyalty.points_returned' => 'Points returned',
			'loyalty.points_reversed' => 'Points adjusted after refund',
			'plan.activated' => 'Plan activated', 'plan.renewed' => 'New subscription visits added', 'plan.extended' => 'Plan extended',
			'plan.withdrawn' => 'Plan cancelled', 'plan.expiring' => 'Plan expiry reminder recorded',
			'plan.expired' => 'Plan expired', 'visit.due' => 'Plan visit reminder recorded'
		);
		return isset( $names[ $type ] ) ? __( $names[ $type ], 'hvacb' )
			: EventRegistry::title( $type, 'customer' );
	}
}
