<?php
namespace HVACB\Notifications;

use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/**
 * F1 immutable event capture. No email, push, credits, cash or booking writes.
 * Event key identifies the actual source-state revision and survives replay.
 */
final class NotificationJournal {
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_notification_events';
	}

	public static function publish_booking( string $type, array $booking, string $revision, array $facts = array() ): int {
		$contract = EventRegistry::contract( $type );
		if ( ! $contract || 'booking' !== (string) ( $contract['topic'] ?? '' ) ||
			! in_array( $contract['source'], array( 'hvacb_booking', 'fluentcart', 'hvacb_payment' ), true ) ) { return 0;
		}
		$business_id = (int) BusinessContext::business_id();
		$id = (int) ( $booking['id'] ?? 0 );
		if ( $business_id < 1 || $id < 1 || (int) ( $booking['business_id'] ?? 0 ) !== $business_id ||
			! empty( $booking['is_test'] ) || '' === trim( $revision ) ) { return 0;
		}

		// Never store customer names, email, phone, street addresses, payment
		// tokens, gateway secrets or other PII in the notification event JSON.
		$approved = array( 'order_id' => true, 'paid_minor' => true, 'refunded_minor' => true,
			'starts_at_utc' => true, 'status' => true, 'confirmation_status' => true,
			'fulfilment_status' => true, 'staff_id' => true, 'currency' => true );
		$public_facts = array_intersect_key( $facts, $approved );
		$key = hash( 'sha256', implode( '|', array( $business_id, $type, $id, $revision ) ) );
		$now = current_time( 'mysql', true );
		$raw = wp_json_encode( $public_facts );
		if ( ! is_string( $raw ) ) { return 0;
		}
		global $wpdb;
		$table = self::table();
		$sql = $wpdb->prepare(
			"INSERT IGNORE INTO {$table} (business_id,event_key,event_type,subject_type,subject_id,subject_revision,facts_json,occurred_at,created_at)
			VALUES (%d,%s,%s,'booking',%d,%s,%s,%s,%s)",
			$business_id, $key, $type, $id, substr( $revision, 0, 100 ), $raw, $now, $now
		);
		if ( false === $wpdb->query( $sql ) ) { return 0;
		}
		$event_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE business_id=%d AND event_key=%s LIMIT 1", $business_id, $key
		) );
		if ( ! $event_id ) { return 0;
		}
		// Reprocessing a duplicate event can safely complete a partially
		// projected recipient thread, but cannot duplicate its event entry.
		foreach ( RecipientAccess::for_booking( $booking, $type ) as $uid => $audience ) {
			NotificationThreads::append_booking( $business_id, (int) $uid, (string) $audience, $id, $event_id );
		}
		if ( in_array( (string) ( $contract['priority'] ?? '' ), array( 'action', 'urgent' ), true ) ) {
			NotificationBatchProcessor::kick();
		}
		return $event_id;
	}
}
