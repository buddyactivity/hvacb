<?php
namespace HVACB\Notifications;

use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/** F2: persist why attention WOULD be sent; no transport is attached. */
final class NotificationDecisions {
	/** Next digest at a chosen business-local hour, represented in UTC. */
	private static function next_digest_utc( int $now, string $timezone, int $hour ): string {
		try {
			$zone = new \DateTimeZone( $timezone ?: 'UTC' );
			$local = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
			$target = $local->setTime( max( 0, min( 23, $hour ) ), 0, 0 );
			if ( $target->getTimestamp() <= $now ) { $target = $target->modify( '+1 day' );
			}
			return gmdate( 'Y-m-d H:i:s', $target->getTimestamp() );
		} catch ( \Exception $e ) {
			return gmdate( 'Y-m-d H:i:s', $now + 86400 );
		}
	}

	public static function record( int $business_id, int $uid, string $recipient, int $event_id, int $thread_id, array $booking ): bool {
		if ( $business_id < 1 || $uid < 1 || $event_id < 1 || $thread_id < 1 ) { return false;
		}
		if ( (int) ( $booking['business_id'] ?? 0 ) !== $business_id ) { return false;
		}
		global $wpdb;
		$event_table = $wpdb->prefix . 'hvacb_notification_events';
		$decision_table = $wpdb->prefix . 'hvacb_notification_decisions';
		$members = $wpdb->prefix . 'hvacb_notification_thread_events';
		$event = $wpdb->get_row( $wpdb->prepare(
			"SELECT event_type, subject_id FROM {$event_table} WHERE id=%d AND business_id=%d AND subject_type='booking' LIMIT 1",
			$event_id, $business_id
		), ARRAY_A );
		if ( ! $event || (int) $event['subject_id'] !== (int) $booking['id'] ) { return false;
		}
		$type = (string) $event['event_type'];
		$settings = NotificationSettings::get();
		$timezone = (string) BusinessContext::get()->getTimezone();
		$now = time();
		$context = NotificationPolicy::quiet_window( $now, $timezone, $settings );
		$context['timestamp'] = $now;
		// A timely reschedule (next two hours) must not be deferred by routine
		// quiet hours when it materially affects an upcoming appointment.
		if ( 'booking.rescheduled' === $type && ! empty( $booking['starts_at_utc'] ) ) {
			$start = strtotime( (string) $booking['starts_at_utc'] . ' UTC' );
			$context['time_sensitive'] = $start && $start > $now && $start <= $now + 7200;
		}
		if ( 'booking.requested' === $type && ! empty( $booking['starts_at_utc'] ) ) {
			$starts = strtotime( (string) $booking['starts_at_utc'] . ' UTC' );
			$context['time_sensitive'] = $starts && $starts > $now && $starts <= $now + 3600;
		}
		if ( 'booking.rescheduled' === $type ) {
			$prior = $wpdb->get_var( $wpdb->prepare(
				"SELECT MAX(e.occurred_at) FROM {$members} m
				INNER JOIN {$event_table} e ON e.id=m.event_id AND e.business_id=m.business_id
				WHERE m.business_id=%d AND m.thread_id=%d AND e.id<>%d
				AND e.event_type IN ('booking.rescheduled','booking.confirmed') AND e.subject_id=%d",
				$business_id, $thread_id, $event_id, (int) $booking['id']
			) );
			$prior_time = $prior ? strtotime( (string) $prior . ' UTC' ) : 0;
			$context['recent_schedule_update'] = $prior_time > 0 && $prior_time <= $now && $prior_time >= $now - 300;
		}
		if ( 'payment.settled' === $type ) {
			$recent = $wpdb->get_var( $wpdb->prepare(
				"SELECT MAX(e.occurred_at) FROM {$members} m
				INNER JOIN {$event_table} e ON e.id=m.event_id AND e.business_id=m.business_id
				WHERE m.business_id=%d AND m.thread_id=%d AND e.event_type='service.completed' AND e.subject_id=%d",
				$business_id, $thread_id, (int) $booking['id']
			) );
			$when = $recent ? strtotime( (string) $recent . ' UTC' ) : 0;
			$context['recent_completion'] = $when > 0 && $when <= $now && $when >= $now - 300;
		}
		// Never infer complaint state from user activity or marketing from email
		// availability. Until verified case and consent adapters exist, fail
		// closed for optional promotion.
		$context['complaint_open'] = false;
		$context['marketing_consented'] = false;
		$plan = NotificationPolicy::decide( $type, $recipient, $settings, $context );
		// Daily digests follow the BUSINESS timezone, not the web server
		// timezone. F3 stores the intended slot; no digest is sent yet.
		if ( 'digest' === $plan['action'] && '' === (string) $plan['available_at'] ) {
			$plan['available_at'] = self::next_digest_utc( $now, $timezone, (int) $settings['digest_hour'] );
		}
		// True SQL NULL is required for an unscheduled action. Passing null
		// through a string placeholder can become '' and fail strict DATETIME.
		$eligible = (string) $plan['available_at'];
		$sql = "INSERT IGNORE INTO {$decision_table}
			(business_id,event_id,recipient_user_id,action,reason_code,priority,topic_key,policy_mode,eligible_at,policy_version,created_at)
			VALUES (%d,%d,%d,%s,%s,%s,%s,%s," . ( '' !== $eligible ? '%s' : 'NULL' ) . ",%s,%s)";
		$args = array( $business_id, $event_id, $uid, (string) $plan['action'],
			(string) $plan['reason_code'], (string) $plan['priority'],
			(string) $plan['topic'], (string) $plan['mode'] );
		if ( '' !== $eligible ) { $args[] = $eligible;
		}
		$args[] = NotificationPolicy::VERSION;
		$args[] = current_time( 'mysql', true );
		$result = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		if ( false === $result ) { return false;
		}
		$decision_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$decision_table} WHERE business_id=%d AND event_id=%d AND recipient_user_id=%d LIMIT 1",
			$business_id, $event_id, $uid
		) );
		if ( ! $decision_id ) { return false;
		}
		return NotificationBatches::stage( $business_id, $uid, $recipient, (int) $booking['id'],
			$thread_id, $event_id, $decision_id, $type, $plan );
	}
}
