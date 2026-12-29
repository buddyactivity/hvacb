<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/** F1 private in-app recipient thread projection; operational booking history lives in booking_activity. */
final class NotificationThreads {
	private static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_notification_' . $suffix;
	}

	public static function append_booking( int $business_id, int $uid, string $audience, int $booking_id, int $event_id ): bool {
		if ( ! $business_id || ! $uid || ! $booking_id || ! $event_id ||
			! in_array( $audience, array( 'team', 'customer' ), true ) ) { return false;
		}
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal || (int) $principal['business_id'] !== $business_id ||
			$principal['type'] !== $audience ) { return false;
		}

		$booking = ( new BookingRepository() )->find( $booking_id );
		if ( ! $booking || ! RecipientAccess::can_read_booking( $uid, $booking ) ) { return false;
		}
		global $wpdb;
		$threads = self::table( 'threads' );
		$items = self::table( 'thread_events' );
		$topic = 'booking:' . $booking_id;
		$now = current_time( 'mysql', true );

		if ( false === $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$threads} (business_id,recipient_user_id,recipient_type,topic_key,last_event_id,read_through_event_id,created_at,updated_at)
			VALUES (%d,%d,%s,%s,0,0,%s,%s)",
			$business_id, $uid, $audience, $topic, $now, $now
		) ) ) { return false;
		}

		$thread_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$threads} WHERE business_id=%d AND recipient_user_id=%d AND topic_key=%s LIMIT 1",
			$business_id, $uid, $topic
		) );
		if ( ! $thread_id ) { return false;
		}
		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$items} (business_id,thread_id,event_id,created_at) VALUES (%d,%d,%d,%s)",
			$business_id, $thread_id, $event_id, $now
		) );
		if ( false === $inserted ) { return false;
		}

		// F2 records a deterministic, inspectable attention PLAN instead of a
		// hardcoded inbox-only decision. There is still no transport attached.
		// Repair projection if an earlier request inserted the membership but
		// failed before advancing last_event_id. A replay must be safe and
		// must not artificially bump the thread timestamp for old duplicates.
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE {$threads} SET updated_at=IF(last_event_id < %d,%s,updated_at),
			last_event_id=GREATEST(last_event_id,%d) WHERE id=%d AND business_id=%d",
			$event_id, $now, $event_id, $thread_id, $business_id
		) );
		if ( false === $updated ) { return false;
		}
		return NotificationDecisions::record( $business_id, $uid, $audience, $event_id, $thread_id, $booking );
	}

	/** List only the caller's active, authorized booking threads. */
	public static function list_for( int $uid, int $limit = 30 ): array {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal ) { return array();
		}
		global $wpdb;
		$threads = self::table( 'threads' );
		$events = self::table( 'events' );
		$limit = max( 1, min( 50, $limit ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT t.id,t.topic_key,t.last_event_id,t.read_through_event_id,t.updated_at,
			e.event_type,e.subject_type,e.subject_id
			FROM {$threads} t
			INNER JOIN {$events} e ON e.id=t.last_event_id AND e.business_id=t.business_id
			WHERE t.business_id=%d AND t.recipient_user_id=%d AND t.recipient_type=%s
			ORDER BY t.updated_at DESC LIMIT %d",
			(int) $principal['business_id'], $uid, (string) $principal['type'], $limit
		), ARRAY_A ) ?: array();
		$out = array();
		$repo = new BookingRepository();
		foreach ( $rows as $row ) {
			$preview = null;
			$type = (string) $row['subject_type'];
			$id = (int) $row['subject_id'];
			if ( 'booking' === $type ) {
				$booking = $repo->find( $id );
				if ( ! $booking || ! RecipientAccess::can_read_booking( $uid, $booking ) ) { continue;
				}
				$reference = (string) $booking['booking_id'];
			} else {
				if ( ! DomainNotificationJournal::authorized( $uid, $type, $id ) ) { continue;
				}
				$reference = self::subject_label( $type );
				$preview = DomainNotificationComposer::preview( $uid, $type, $id );
				if ( empty( $preview['valid'] ) ) { continue;
				}
			}
			$out[] = array(
				'id' => (int) $row['id'],
				'topic' => $type,
				'booking_reference' => $reference,
				'booking_id' => 'booking' === $type ? $id : 0,
				'title' => $preview ? (string) $preview['title'] : EventRegistry::title( (string) $row['event_type'], (string) $principal['type'] ),
				'summary' => $preview ? (string) $preview['body'] : '',
				'event_type' => (string) $row['event_type'],
				'unread' => (int) $row['last_event_id'] > (int) $row['read_through_event_id'],
				'updated_at_utc' => (string) $row['updated_at'],
			);
		}
		return $out;
	}

	private static function subject_label( string $type ): string {
		return array( 'points' => 'Loyalty points', 'reward' => 'Rewards', 'referral' => 'Referrals', 'plan' => 'Service plan', 'visit' => 'Scheduled visit' )[ $type ] ?? 'Booking';
	}

	/** Chronological view of one verified private conversation, without PII. */
	public static function detail_for( int $uid, int $thread_id ): ?array {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal || $thread_id < 1 ) { return null;
		}
		global $wpdb;
		$threads = self::table( 'threads' );
		$events = self::table( 'events' );
		$items = self::table( 'thread_events' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id,topic_key,recipient_type,last_event_id,read_through_event_id FROM {$threads}
			WHERE id=%d AND business_id=%d AND recipient_user_id=%d AND recipient_type=%s LIMIT 1",
			$thread_id, (int) $principal['business_id'], $uid, (string) $principal['type']
		), ARRAY_A );
		if ( ! $row || ! preg_match( '/^(booking|points|reward|referral|plan|visit):([0-9]+)$/D', (string) $row['topic_key'], $parts ) ) { return null;
		}
		$type = (string) $parts[1];
		$subject_id = (int) $parts[2];
		$booking = 'booking' === $type ? ( new BookingRepository() )->find( $subject_id ) : null;
		if ( 'booking' === $type ? ( ! $booking || ! RecipientAccess::can_read_booking( $uid, $booking ) )
			: ! DomainNotificationJournal::authorized( $uid, $type, $subject_id ) ) { return null;
		}
		$entries = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.id,e.event_type,e.occurred_at FROM {$items} i
			INNER JOIN {$events} e ON e.id=i.event_id AND e.business_id=i.business_id
			WHERE i.thread_id=%d AND i.business_id=%d AND e.subject_type=%s AND e.subject_id=%d
			ORDER BY e.id DESC LIMIT 50",
			$thread_id, (int) $principal['business_id'], $type, $subject_id
		), ARRAY_A ) ?: array();
		return array(
			'id' => $thread_id,
			'booking_reference' => $booking ? (string) $booking['booking_id'] : self::subject_label( $type ),
			'topic' => $type,
			'unread' => (int) $row['last_event_id'] > (int) $row['read_through_event_id'],
			'events' => array_map( static function ( array $event ) use ( $principal, $type ) {
				return array(
					'event_type' => (string) $event['event_type'],
					'title' => 'booking' !== $type ? DomainNotificationComposer::history_title( (string) $event['event_type'] ) : EventRegistry::title( (string) $event['event_type'], (string) $principal['type'] ),
					'occurred_at_utc' => (string) $event['occurred_at'],
				);
			}, array_reverse( $entries ) ),
		);
	}

	/** Mark only your own currently authorized thread read. Does not perform any booking action. */
	public static function mark_read( int $uid, int $thread_id ): bool {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal || $thread_id < 1 ) { return false;
		}
		global $wpdb;
		$threads = self::table( 'threads' );
		$events = self::table( 'events' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT e.subject_type,e.subject_id FROM {$threads} t
			INNER JOIN {$events} e ON e.id=t.last_event_id AND e.business_id=t.business_id
			WHERE t.id=%d AND t.business_id=%d AND t.recipient_user_id=%d AND t.recipient_type=%s LIMIT 1",
			$thread_id, (int) $principal['business_id'], $uid, (string) $principal['type']
		), ARRAY_A );
		if ( ! $row ) { return false;
		}
		$type = (string) $row['subject_type'];
		$id = (int) $row['subject_id'];
		if ( 'booking' === $type ) {
			$booking = ( new BookingRepository() )->find( $id );
			if ( ! $booking || ! RecipientAccess::can_read_booking( $uid, $booking ) ) { return false;
			}
		} elseif ( ! DomainNotificationJournal::authorized( $uid, $type, $id ) ) {
			return false;
		}
		return false !== $wpdb->query( $wpdb->prepare(
			"UPDATE {$threads} SET read_through_event_id=GREATEST(read_through_event_id,last_event_id)
			WHERE id=%d AND business_id=%d AND recipient_user_id=%d",
			$thread_id, (int) $principal['business_id'], $uid
		) );
	}
}
