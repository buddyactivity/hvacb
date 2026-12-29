<?php
namespace HVACB\Notifications;

use HVACB\Growth\RedemptionStore;
use HVACB\Plans\EntitlementStore;
use HVACB\Plans\VisitStore;

defined( 'ABSPATH' ) || exit;

/**
 * F8 unified planning for non-booking source events.
 *
 * Describes WHETHER a verified event could deserve a future interruption,
 * WITHOUT creating an external batch, sending email or enabling Web Push.
 * Bookings already use NotificationPolicy / NotificationBatches.
 */
final class DomainAttentionPlanner {
	const VERSION = 'domain-f8-v1';

	/** All groups use the existing decision.topic_key contract. */
	public static function group( string $subject, int $id, int $uid ): string {
		if ( 'points' === $subject ) { return 'points:' . $uid;
		}
		if ( 'visit' === $subject ) {
			$slot = VisitStore::find( $id );
			$plan_id = (int) ( $slot['entitlement_id'] ?? 0 );
			return $plan_id > 0 ? 'plan:' . $plan_id : 'visit:' . $id;
		}
		return $subject . ':' . $id;
	}

	/** A stale source event is still history, never a current phone alert. */
	private static function current( string $type, string $subject, int $id ): bool {
		if ( 'points' === $subject ) { return true; // Native proof is supplied by the producer.
		}
		if ( 'reward' === $subject ) {
			$r = ( new RedemptionStore() )->find( $id );
			if ( ! $r ) { return false;
			}
			$required = array( 'reward.unlocked' => 'issued',
				'reward.redeemed' => 'used', 'reward.rejected' => 'rejected' );
			return isset( $required[ $type ] ) &&
				(string) $r['status'] === $required[ $type ];
		}
		if ( 'referral' === $subject && 'referral.qualified' === $type ) {
			global $wpdb;
			$status = (string) $wpdb->get_var( $wpdb->prepare(
				"SELECT status FROM {$wpdb->prefix}hvacb_referral_attributions WHERE id=%d", $id
			) );
			return 'qualified' === $status;
		}
		if ( 'plan' === $subject ) {
			$plan = EntitlementStore::find( $id );
			if ( ! $plan ) { return false;
			}
			$status = (string) $plan['status'];
			if ( in_array( $type, array( 'plan.activated', 'plan.extended' ), true ) ) {
				return 'active' === $status;
			}
			if ( 'plan.withdrawn' === $type ) { return 'cancelled' === $status;
			}
			if ( 'plan.expired' === $type ) { return 'expired' === $status;
			}
			if ( 'plan.expiring' === $type ) {
				if ( 'active' !== $status || EntitlementStore::balance( $id ) < 1 ) { return false;
				}
				$expiry = (string) ( $plan['expires_on'] ?? '' );
				$today = current_time( 'Y-m-d' );
				return '' !== $expiry && $expiry >= $today &&
					$expiry <= gmdate( 'Y-m-d', strtotime( $today . ' +14 days' ) );
			}
			return false;
		}
		if ( 'visit' === $subject && 'visit.due' === $type ) {
			$slot = VisitStore::find( $id );
			$plan = $slot ? EntitlementStore::find( (int) $slot['entitlement_id'] ) : null;
			return $plan && 'active' === (string) $plan['status'] &&
				in_array( (string) $slot['status'], array( 'due', 'missed' ), true );
		}
		return false;
	}

	/** One canonical native email switch, saved by the owner in Notifications. */
	private static function native_plan_email_configured( string $type ): bool {
		$kinds = array( 'plan.activated' => 'activated', 'plan.expired' => 'expired',
			'plan.expiring' => 'expiring', 'visit.due' => 'visit_due' );
		if ( ! isset( $kinds[ $type ] ) ) { return false;
		}
		$values = \HVACB\Plans\PlanMail::settings();
		return ! empty( $values[ 'email_' . $kinds[ $type ] ] );
	}

	/**
	 * Record-ready decision. All F8 domain events stay inbox_only.
	 * reason_code exposes a safe audit trail of the FUTURE attention plan.
	 */
	public static function decide( string $type, string $subject, int $id, int $uid ): array {
		$settings = NotificationSettings::get();
		$contract = EventRegistry::contract( $type );
		$priority = $contract ? (string) $contract['priority'] : 'routine';
		$group = self::group( $subject, $id, $uid );
		$reason = 'f8_inbox_only';
		$allowed = DomainNotificationJournal::authorized( $uid, $subject, $id );
		$preview = $allowed ? DomainNotificationComposer::preview( $uid, $subject, $id ) : array();
		if ( ! $allowed || ! $contract || empty( $preview['valid'] ) ) {
			$reason = 'f8_authorization_or_source_unavailable';
		} elseif ( ! self::current( $type, $subject, $id ) ) {
			$reason = 'f8_superseded_event_history';
		} elseif ( 'points' === $subject || 'reward.redeemed' === $type ) {
			// Booking closeout / points thread already provides these facts.
			$reason = 'f8_grouped_with_existing_history';
		} elseif ( self::native_plan_email_configured( $type ) ) {
			// Do not treat configured email as proof of successful delivery.
			// The native PlanMail sender owns its own transactional channel.
			$reason = 'f8_native_email_configured';
		} elseif ( empty( $settings['customer_rewards'] ) &&
			'reward' === $subject ) {
			$reason = 'f8_owner_rewards_quiet';
		} else {
			$pref = RecipientPreferences::for_user( $uid );
			$key = in_array( $subject, array( 'reward', 'referral' ), true ) ? 'rewards' : 'plans';
			if ( ! $pref || empty( $pref[ $key ] ) ) {
				$reason = 'f8_recipient_opted_quiet';
			} else {
				$quiet = NotificationPolicy::quiet_window( time(),
					wp_timezone_string() ?: 'UTC', $pref );
				if ( ! empty( $pref['quiet_enabled'] ) && ! empty( $quiet['quiet'] ) ) {
					$reason = 'f8_quiet_window_candidate';
				} elseif ( 'quiet' === (string) $settings['mode'] ) {
					$reason = 'f8_digest_candidate';
				} else {
					$reason = 'f8_future_attention_candidate';
				}
			}
		}
		return array( 'action' => 'inbox_only', 'reason_code' => $reason,
			'priority' => $priority, 'topic_key' => $group,
			'policy_mode' => (string) $settings['mode'],
			'policy_version' => self::VERSION,
			'delivery_enabled' => false );
	}
}
