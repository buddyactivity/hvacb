<?php
namespace HVACB\Notifications;

use HVACB\Core\BusinessContext;
use HVACB\Growth\RedemptionStore;
use HVACB\Plans\EntitlementStore;
use HVACB\Plans\PlanService;
use HVACB\Plans\VisitStore;

defined( 'ABSPATH' ) || exit;

/** F5 projection of confirmed myCred, reward and plan writes. Inbox only. */
final class DomainNotificationAdapters {
	public static function register(): void {
		add_action( 'hvacb_points_posted', array( __CLASS__, 'booking_points' ), 95, 5 );
		add_action( 'hvacb_account_points_posted', array( __CLASS__, 'account_points' ), 95, 4 );
		add_action( 'hvacb_loyalty_points_reversed', array( __CLASS__, 'reversed' ), 95, 4 );
		add_action( 'hvacb_reward_issued', array( __CLASS__, 'reward_issued' ), 95, 1 );
		add_action( 'hvacb_reward_rejected', array( __CLASS__, 'reward_rejected' ), 95, 1 );
		add_action( 'hvacb_reward_points_returned', array( __CLASS__, 'reward_points_returned' ), 95, 2 );
		add_action( 'hvacb_reward_used', array( __CLASS__, 'reward_used' ), 95, 1 );
		add_action( 'hvacb_referral_qualified', array( __CLASS__, 'referral_qualified' ), 95, 3 );
		add_action( 'hvacb_order_settled', array( __CLASS__, 'used_from_settlement' ), 110, 1 );
		add_action( 'hvacb_plan_granted', array( __CLASS__, 'plan_granted' ), 95, 2 );
		add_action( 'hvacb_plan_renewal_granted', array( __CLASS__, 'plan_renewed' ), 95, 3 );
		add_action( 'hvacb_plan_expired', array( __CLASS__, 'plan_expired' ), 95, 1 );
		add_action( 'hvacb_plan_extended', array( __CLASS__, 'plan_extended' ), 95, 1 );
		add_action( 'hvacb_plan_withdrawn', array( __CLASS__, 'plan_withdrawn' ), 95, 1 );
		add_action( 'hvacb_visit_reminder_recorded', array( __CLASS__, 'visit_due' ), 95, 2 );
		add_action( \HVACB\Plans\PlanGrants::DAILY, array( __CLASS__, 'expiring_plans' ), 45 );
	}

	/** Projection errors must never roll back a real ledger/checkout. */
	private static function safe_publish( string $type, string $subject, int $id, int $uid, string $revision ): void {
		try {
			DomainNotificationJournal::publish( $type, $subject, $id, $uid, $revision );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( 'HVACB F5 inbox projection failed' );
			}
		}
	}

	public static function booking_points( $uid, $points, $source_type, $booking_id, $event_id = 0 ): void {
		if ( (int) $points < 1 || (int) $event_id < 1 || (int) $uid < 1 ) { return;
		}
		self::safe_publish( 'loyalty.points_posted', 'points', (int) $uid, (int) $uid,
			'growth:' . (int) $event_id );
	}

	public static function account_points( $uid, $points, $source_type, $event_id = 0 ): void {
		if ( (int) $points < 1 || (int) $event_id < 1 || (int) $uid < 1 ) { return;
		}
		self::safe_publish( 'loyalty.points_posted', 'points', (int) $uid, (int) $uid,
			'growth:' . (int) $event_id );
	}

	public static function reversed( $uid, $points, $order_id, $reference = 0 ): void {
		if ( (int) $points < 1 || (int) $uid < 1 || (int) $order_id < 1 || (int) $reference < 1 ) { return;
		}
		self::safe_publish( 'loyalty.points_reversed', 'points', (int) $uid, (int) $uid,
			'refund:' . (int) $reference );
	}

	public static function reward_issued( $id ): void {
		self::reward( 'reward.unlocked', (int) $id, array( 'issued' ) );
	}

	public static function reward_points_returned( $uid, $reward_id ): void {
		$uid = (int) $uid;
		$id = (int) $reward_id;
		$record = $id > 0 ? ( new RedemptionStore() )->find( $id ) : null;
		if ( ! $record || 'rejected' !== (string) $record['status'] ||
			(int) $record['wp_user_id'] !== $uid ) { return;
		}
		self::safe_publish( 'loyalty.points_returned', 'points', $uid, $uid,
			'reward:' . $id );
	}

	public static function reward_rejected( $id ): void {
		self::reward( 'reward.rejected', (int) $id, array( 'rejected' ) );
	}

	public static function reward_used( $id ): void {
		self::reward( 'reward.redeemed', (int) $id, array( 'used' ) );
	}

	/** Source settlement has already finalized applied rewards before this callback. */
	/** Confirmed referral reward: customer inbox only, not an extra email. */
	public static function referral_qualified( $uid, $booking_id, $referral_id ): void {
		$uid = (int) $uid;
		$id = (int) $referral_id;
		if ( $uid < 1 || $id < 1 ) { return;
		}
		global $wpdb;
		$match = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_referral_attributions
			 WHERE id=%d AND referrer_user_id=%d AND business_id=%d
			 AND booking_id=%d AND status='qualified'",
			$id, $uid, (int) BusinessContext::business_id(), (int) $booking_id
		) );
		if ( $match ) { self::safe_publish( 'referral.qualified', 'referral', $id, $uid, 'qualified' );
		}
	}

		public static function used_from_settlement( $summary ): void {
		if ( ! is_array( $summary ) || (int) ( $summary['booking_id'] ?? 0 ) < 1 ) { return;
		}
		foreach ( ( new RedemptionStore() )->for_booking( (int) $summary['booking_id'] ) as $row ) {
			if ( 'used' === (string) ( $row['status'] ?? '' ) ) { self::reward_used( (int) $row['id'] );
			}
		}
	}

	private static function reward( string $type, int $id, array $statuses ): void {
		if ( $id < 1 ) { return;
		}
		$r = ( new RedemptionStore() )->find( $id );
		if ( ! $r || ! in_array( (string) $r['status'], $statuses, true ) ||
			(int) $r['business_id'] !== (int) BusinessContext::business_id() ||
			(int) $r['wp_user_id'] < 1 ) { return;
		}
		self::safe_publish( $type, 'reward', $id, (int) $r['wp_user_id'], (string) $r['status'] );
	}

	public static function plan_granted( $id, $booking_id = 0 ): void {
		self::plan( 'plan.activated', (int) $id, 'grant' );
	}

	public static function plan_renewed( $id, $native_order_id = 0, $subscription_id = 0 ): void {
		$entitlement = EntitlementStore::find( (int) $id );
		if ( ! $entitlement || (int) $native_order_id < 1 || (int) $subscription_id < 1 ) { return;
		}
		$rules = (array) ( $entitlement['rules'] ?? array() );
		if ( (int) ( $rules['native_order_id'] ?? 0 ) !== (int) $native_order_id ||
			(int) ( $rules['subscription_id'] ?? 0 ) !== (int) $subscription_id ) { return;
		}
		self::plan( 'plan.renewed', (int) $id, 'sub:' . (int) $subscription_id . ':paid-order:' . (int) $native_order_id );
	}

	public static function plan_expired( $id ): void {
		self::plan( 'plan.expired', (int) $id, 'expiry' );
	}

	public static function plan_extended( $id ): void {
		$e = EntitlementStore::find( (int) $id );
		if ( $e && 'active' === (string) $e['status'] ) { self::plan( 'plan.extended', (int) $id, 'expires:' . (string) $e['expires_on'] );
		}
	}

	public static function plan_withdrawn( $id ): void {
		$e = EntitlementStore::find( (int) $id );
		if ( $e && 'cancelled' === (string) $e['status'] ) { self::plan( 'plan.withdrawn', (int) $id, 'withdrawn:' . (string) $e['updated_at'] );
		}
	}

	private static function plan( string $type, int $id, string $revision ): void {
		$e = $id > 0 ? EntitlementStore::find( $id ) : null;
		if ( ! $e || (int) $e['wp_user_id'] < 1 ) { return;
		}
		if ( 'plan.activated' === $type && 'active' !== (string) $e['status'] ) { return;
		}
		if ( 'plan.expired' === $type && 'expired' !== (string) $e['status'] ) { return;
		}
		self::safe_publish( $type, 'plan', $id, (int) $e['wp_user_id'], $revision );
	}

	/** One private expiry notice per entitlement and current expiration date. */
	public static function expiring_plans(): void {
		if ( ! PlanService::enabled() ) { return;
		}
		global $wpdb;
		$today = PlanService::today();
		$until = wp_date( 'Y-m-d', strtotime( $today . ' +14 days' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}hvacb_entitlements
			WHERE status='active' AND expires_on >= %s AND expires_on <= %s
			ORDER BY expires_on,id LIMIT 200",
			$today, $until
		), ARRAY_A ) ?: array();
		foreach ( $rows as $row ) {
			$e = EntitlementStore::find( (int) $row['id'] );
			if ( ! $e || (int) $e['wp_user_id'] < 1 ||
				EntitlementStore::balance( (int) $e['id'] ) < 1 ) { continue;
			}
			self::safe_publish( 'plan.expiring', 'plan', (int) $e['id'], (int) $e['wp_user_id'],
				'expires:' . (string) $e['expires_on'] );
		}
	}

	/** Fires only after the visit reminder count was written. */
	public static function visit_due( $visit_id, $reminder_count ): void {
		$id = (int) $visit_id;
		$slot = $id > 0 ? VisitStore::find( $id ) : null;
		if ( ! $slot || (int) ( $slot['reminders_sent'] ?? 0 ) < (int) $reminder_count ||
			! in_array( (string) $slot['status'], array( 'due', 'missed' ), true ) ) { return;
		}
		$e = EntitlementStore::find( (int) $slot['entitlement_id'] );
		if ( ! $e || (int) $e['wp_user_id'] < 1 || 'active' !== (string) $e['status'] ) { return;
		}
		self::safe_publish( 'visit.due', 'visit', $id, (int) $e['wp_user_id'],
			'reminder:' . (int) $reminder_count );
	}
}
