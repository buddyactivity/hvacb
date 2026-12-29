<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Durable F3 attention queue. A batch holds related decisions, not copies of
 * messages. Its revision changes only for a NEW event/recipient decision.
 * Delivery remains disabled until an authenticated transport exists.
 */
final class NotificationBatches {
	public static function group_key( string $type, int $booking_id, string $action, int $timestamp ): string {
		if ( 'digest' === $action ) {
			return 'daily:digest:' . gmdate( 'Ymd', $timestamp );
		}
		if ( 'booking.requested' === $type && 'digest_pending' === $action ) {
			return 'approval:window:' . (int) floor( $timestamp / 300 );
		}
		if ( in_array( $type, array( 'service.completed', 'payment.settled' ), true ) ) {
			return 'booking:' . $booking_id . ':closeout';
		}
		if ( in_array( $type, array( 'booking.confirmed', 'booking.rescheduled' ), true ) ) {
			return 'booking:' . $booking_id . ':schedule';
		}
		if ( 'booking.cancelled' === $type ) { return 'booking:' . $booking_id . ':cancel';
		}
		if ( 'payment.refunded' === $type ) { return 'booking:' . $booking_id . ':refund';
		}
		if ( 'payment.failed' === $type ) { return 'booking:' . $booking_id . ':payment_problem';
		}
		return 'booking:' . $booking_id . ':' . sanitize_key( str_replace( '.', '_', $type ) );
	}

	public static function stage( int $business_id, int $uid, string $recipient, int $booking_id, int $thread_id,
		int $event_id, int $decision_id, string $type, array $plan ): bool {
		if ( ! $business_id || ! $uid || ! $booking_id || ! $thread_id || ! $event_id || ! $decision_id ) { return false;
		}
		if ( ! in_array( $recipient, array( 'team', 'customer' ), true ) ) { return false;
		}
		$action = (string) ( $plan['action'] ?? '' );
		if ( in_array( $action, array( 'inbox_only', 'suppress_external' ), true ) ) { return true;
		}

		$now_epoch = time();
		$now = current_time( 'mysql', true );
		$due = (string) ( $plan['available_at'] ?? '' );
		if ( '' === $due || strtotime( $due . ' UTC' ) < $now_epoch ) { $due = $now;
		}
		$key = self::group_key( $type, $booking_id, $action,
			'digest' === $action ? (int) strtotime( $due . ' UTC' ) : $now_epoch );
		global $wpdb;
		$table = $wpdb->prefix . 'hvacb_notification_batches';
		$items = $wpdb->prefix . 'hvacb_notification_batch_events';
		$ok = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$table}
			(business_id,recipient_user_id,recipient_type,batch_key,thread_id,latest_event_id,revision,priority,state,available_at,first_planned_at,updated_at)
			VALUES (%d,%d,%s,%s,%d,0,0,%s,'pending',%s,%s,%s)",
			$business_id, $uid, $recipient, $key, $thread_id, (string) $plan['priority'], $due, $now, $now
		) );
		if ( false === $ok ) { return false;
		}
		$batch_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE business_id=%d AND recipient_user_id=%d AND batch_key=%s LIMIT 1",
			$business_id, $uid, $key
		) );
		if ( ! $batch_id ) { return false;
		}
		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$items} (business_id,batch_id,decision_id,created_at) VALUES (%d,%d,%d,%s)",
			$business_id, $batch_id, $decision_id, $now
		) );
		if ( false === $inserted ) { return false;
		}
		if ( 0 === (int) $inserted ) { return true;
		}

		// New booking facts replace a not-yet-delivered version, not multiply
		// customer interruptions. Cap a rolling merge window at five minutes.
		// Immediate urgent conditions preempt routine batching.
		$urgent = in_array( (string) $plan['priority'], array( 'urgent', 'action' ), true ) && 'immediate' === $action;
		$is_digest = 'digest' === $action;
		return false !== $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET latest_event_id=GREATEST(latest_event_id,%d),
			revision=revision+1, priority=%s,
			available_at=CASE
				WHEN %d=1 OR state IN ('preview_ready','suppressed','released') THEN %s
				WHEN %d=1 THEN LEAST(available_at,%s)
				ELSE LEAST(GREATEST(available_at,%s),DATE_ADD(first_planned_at, INTERVAL 300 SECOND)) END,
			first_planned_at=IF(state IN ('preview_ready','suppressed','released'),%s,first_planned_at),
			last_released_at=NULL, preview_title='',preview_body='',prepared_at=NULL,
			lease_token='',lease_expires_at=NULL,
			state='pending', updated_at=%s
			WHERE id=%d AND business_id=%d",
			$event_id, (string) $plan['priority'], $urgent ? 1 : 0, $due,
			$is_digest ? 1 : 0, $due, $due, $now, $now, $batch_id, $business_id
		) );
	}

	/** Safe recipient-specific debugging projection, not a delivery API. */
	public static function summary( int $business_id, int $uid, int $limit = 20 ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'hvacb_notification_batches';
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT id,batch_key,revision,state,priority,available_at,latest_event_id
			FROM {$table} WHERE business_id=%d AND recipient_user_id=%d
			ORDER BY updated_at DESC LIMIT %d",
			$business_id, $uid, max( 1, min( 50, $limit ) )
		), ARRAY_A ) ?: array();
	}
}
