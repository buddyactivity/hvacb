<?php
namespace HVACB\Notifications;

use HVACB\Core\BusinessContext;
use HVACB\Identity\PortalCustomer;
use HVACB\Plans\EntitlementStore;
use HVACB\Plans\VisitStore;
use HVACB\Growth\RedemptionStore;

defined( 'ABSPATH' ) || exit;

/**
 * F5 confirmed non-booking events, independent of the booking journal.
 * NO customer emails or Web Push are queued here: non-booking composers
 * have not yet passed source-state and device tests.
 */
final class DomainNotificationJournal {
	const SUBJECTS = array( 'points', 'reward', 'referral', 'plan', 'visit' );

	public static function authorized( int $uid, string $subject, int $id ): bool {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal || 'customer' !== $principal['type'] || $id < 1 ) { return false;
		}
		if ( 'points' === $subject ) { return $uid === $id;
		}
		if ( 'referral' === $subject ) {
			global $wpdb;
			$ref = $wpdb->get_row( $wpdb->prepare(
				"SELECT business_id,referrer_user_id,status FROM {$wpdb->prefix}hvacb_referral_attributions WHERE id=%d",
				$id
			), ARRAY_A );
			return is_array( $ref ) && (int) $ref['business_id'] === (int) $principal['business_id']
				&& (int) $ref['referrer_user_id'] === $uid;
			// Historical qualification remains visible if a later refund changes status.
		}
		if ( 'reward' === $subject ) {
			$r = ( new RedemptionStore() )->find( $id );
			return is_array( $r ) && (int) $r['business_id'] === (int) $principal['business_id'] &&
				(int) $r['wp_user_id'] === $uid && (int) $r['wp_user_id'] > 0 &&
				(string) $r['status'] !== 'void';
		}
		if ( 'plan' === $subject || 'visit' === $subject ) {
			$slot = 'visit' === $subject ? VisitStore::find( $id ) : null;
			if ( 'visit' === $subject && ( ! $slot || (int) ( $slot['entitlement_id'] ?? 0 ) < 1 ) ) { return false;
			}
			$e = EntitlementStore::find( $slot ? (int) $slot['entitlement_id'] : $id );
			$customer = PortalCustomer::for_user( $uid );
			if ( ! $e || ! $customer ) { return false;
			}
			// Entitlements were designed for one business per WordPress
			// installation and have no business_id column: require exact
			// verified user AND email instead of shared phone/contact.
			return (int) $e['wp_user_id'] === $uid &&
				'' !== (string) $e['customer_email'] &&
				strtolower( (string) $e['customer_email'] ) === strtolower( (string) $customer['email'] );
		}
		return false;
	}

	public static function publish( string $type, string $subject, int $id, int $uid, string $revision ): bool {
		$contract = EventRegistry::contract( $type );
		if ( ! $contract || ! in_array( $subject, self::SUBJECTS, true ) ||
			! in_array( 'customer', (array) $contract['audience'], true ) ||
			$id < 1 || $uid < 1 || '' === trim( $revision ) ||
			! self::authorized( $uid, $subject, $id ) ) { return false;
		}
		$business_id = (int) BusinessContext::business_id();
		if ( $business_id < 1 ) { return false;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'hvacb_notification_events';
		$now = current_time( 'mysql', true );
		$key = hash( 'sha256', implode( '|', array( $business_id, $uid, $subject, $id, $type, $revision ) ) );
		$insert = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$table} (business_id,event_key,event_type,subject_type,subject_id,subject_revision,facts_json,occurred_at,created_at)
			VALUES (%d,%s,%s,%s,%d,%s,'{}',%s,%s)",
			$business_id, $key, $type, $subject, $id, substr( $revision, 0, 100 ), $now, $now
		) );
		if ( false === $insert ) { return false;
		}
		$event_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE business_id=%d AND event_key=%s LIMIT 1", $business_id, $key
		) );
		if ( ! $event_id ) { return false;
		}
		return self::append( $business_id, $uid, $subject, $id, $event_id, $type );
	}

	private static function append( int $business_id, int $uid, string $subject, int $id, int $event_id, string $type ): bool {
		if ( ! self::authorized( $uid, $subject, $id ) ) { return false;
		}
		global $wpdb;
		$threads = $wpdb->prefix . 'hvacb_notification_threads';
		$items = $wpdb->prefix . 'hvacb_notification_thread_events';
		$decisions = $wpdb->prefix . 'hvacb_notification_decisions';
		$topic = $subject . ':' . $id;
		$now = current_time( 'mysql', true );
		if ( false === $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$threads} (business_id,recipient_user_id,recipient_type,topic_key,last_event_id,read_through_event_id,created_at,updated_at)
			VALUES (%d,%d,'customer',%s,0,0,%s,%s)", $business_id, $uid, $topic, $now, $now
		) ) ) { return false;
		}
		$thread = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$threads} WHERE business_id=%d AND recipient_user_id=%d AND recipient_type='customer' AND topic_key=%s LIMIT 1",
			$business_id, $uid, $topic
		) );
		if ( ! $thread ) { return false;
		}
		if ( false === $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$items} (business_id,thread_id,event_id,created_at) VALUES (%d,%d,%d,%s)",
			$business_id, $thread, $event_id, $now
		) ) ) { return false;
		}
		// Shared F8 planning annotates the SAME decision ledger as bookings.
		// No outbound batch is staged: original transactional PlanMail and
		// booking emails are still separate; domain phone push is disabled.
		try {
			$plan = DomainAttentionPlanner::decide( $type, $subject, $id, $uid );
		} catch ( \Throwable $error ) {
			// Failed planning must not erase the confirmed private history.
			$plan = array( 'action' => 'inbox_only',
				'reason_code' => 'f8_planning_unavailable',
				'priority' => 'routine', 'topic_key' => $topic,
				'policy_mode' => NotificationSettings::get()['mode'],
				'policy_version' => DomainAttentionPlanner::VERSION );
		}
		$wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$decisions} (business_id,event_id,recipient_user_id,
			action,reason_code,priority,topic_key,policy_mode,policy_version,created_at)
			VALUES (%d,%d,%d,%s,%s,%s,%s,%s,%s,%s)",
			$business_id, $event_id, $uid, (string) $plan['action'],
			(string) $plan['reason_code'], (string) $plan['priority'],
			(string) $plan['topic_key'], (string) $plan['policy_mode'],
			(string) $plan['policy_version'], $now
		) );
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE {$threads} SET updated_at=IF(last_event_id<%d,%s,updated_at),
			last_event_id=GREATEST(last_event_id,%d) WHERE id=%d AND business_id=%d",
			$event_id, $now, $event_id, $thread, $business_id
		) );
		return false !== $updated;
	}
}
