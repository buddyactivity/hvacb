<?php
namespace HVACB\Notifications;

use HVACB\Admin\Bookings\Scope;
use HVACB\Booking\BookingListData;
use HVACB\Booking\NextStep;
use HVACB\Reputation\Cases;
use HVACB\Support\Currency;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * The Inbox read model: one page of work, built with a fixed number of queries
 * whatever the row count. The old page loaded every booking separately inside
 * the row loop; this batches bookings, quotes and order links.
 *
 * Authority is unchanged. A row exists only where a notification thread exists
 * for this recipient, RecipientAccess still decides what they may read, and
 * Scope still limits a team member to their own jobs (plus, in the shared queue,
 * the bookings nobody has yet).
 */
final class InboxQuery {

	const PAGE_SIZE = 25;

	/** Per-person snooze store: thread id => unix time it returns. */
	const SNOOZE_META = 'hvacb_inbox_snoozed';

	/** One person cannot put aside more than this many jobs at once. */
	const SNOOZE_LIMIT = 100;

	private static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_notification_' . $suffix;
	}

	/**
	 * One page of the caller's own queue.
	 *
	 * @param int    $uid    The recipient.
	 * @param string $lane   A lane key from InboxLanes, or '' for every lane.
	 * @param string $filter 'all', 'mine' or 'unassigned'.
	 * @param int    $offset Rows to skip.
	 * @return array{rows:array,counts:array,has_more:bool}
	 */
	public static function page( int $uid, string $lane = '', string $filter = 'all', int $offset = 0 ): array {
		$empty = array(
			'rows'     => array(),
			'counts'   => array( 'needs' => 0, 'updates' => 0, 'earlier' => 0, 'issues' => 0 ),
			'has_more' => false,
		);

		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal || 'team' !== (string) $principal['type'] ) {
			return $empty;
		}
		$business = (int) $principal['business_id'];
		$scope    = Scope::staff_id();
		if ( PHP_INT_MAX === $scope ) {
			return $empty; // a staff login with no active staff record sees nothing
		}

		$rows = self::booking_rows( $business, $uid, $scope );
		$rows = array_merge( $rows, self::issue_rows( $business ) );

		// Newest first within a lane; the lane itself is the ordering that matters.
		usort( $rows, static function ( $a, $b ) {
			return strcmp( (string) $b['sort_at'], (string) $a['sort_at'] );
		} );

		$counts = array( 'needs' => 0, 'updates' => 0, 'earlier' => 0, 'issues' => 0 );
		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row['lane'] ] ) ) {
				$counts[ $row['lane'] ]++;
			}
		}

		$visible = array_values( array_filter( $rows, static function ( $row ) use ( $lane, $filter ) {
			if ( '' !== $lane && $row['lane'] !== $lane ) {
				return false;
			}
			if ( 'mine' === $filter && empty( $row['is_mine'] ) ) {
				return false;
			}
			if ( 'unassigned' === $filter && ! empty( $row['staff_id'] ) ) {
				return false;
			}
			return true;
		} ) );

		$offset = max( 0, $offset );
		$page   = array_slice( $visible, $offset, self::PAGE_SIZE );

		return array(
			'rows'     => $page,
			'counts'   => $counts,
			'has_more' => count( $visible ) > ( $offset + count( $page ) ),
		);
	}

	/** Every booking thread this recipient holds, as queue rows. */
	private static function booking_rows( int $business, int $uid, int $scope ): array {
		global $wpdb;
		$threads = self::table( 'threads' );
		$events  = self::table( 'events' );
		// In the shared queue a team member also holds the bookings nobody has yet.
		$shares  = Scope::shares_queue();

		// 300 is a hard ceiling on one person's open conversations, not a page size.
		$raw = $wpdb->get_results( $wpdb->prepare(
			"SELECT t.id, t.topic_key, t.last_event_id, t.read_through_event_id, t.updated_at,
			e.event_type, e.subject_id
			FROM {$threads} t
			INNER JOIN {$events} e ON e.id = t.last_event_id AND e.business_id = t.business_id
			WHERE t.business_id = %d AND t.recipient_user_id = %d AND t.recipient_type = 'team'
			AND e.subject_type = 'booking'
			ORDER BY t.updated_at DESC LIMIT 300",
			$business, $uid
		), ARRAY_A );
		$raw = is_array( $raw ) ? $raw : array();
		if ( ! $raw ) {
			return array();
		}

		$ids = array();
		foreach ( $raw as $row ) {
			$ids[] = (int) $row['subject_id'];
		}
		$bookings = self::bookings_by_id( $business, array_unique( $ids ) );
		if ( ! $bookings ) {
			return array();
		}

		$found  = array_keys( $bookings );
		$quotes = BookingListData::quotes_for( $found );
		$links  = BookingListData::order_links_for( $found );
		$staff  = self::staff_names();
		$naps   = self::snoozes( $uid );
		$now    = time();
		$out    = array();

		foreach ( $raw as $row ) {
			$booking_id = (int) $row['subject_id'];
			if ( ! isset( $bookings[ $booking_id ] ) ) {
				continue; // deleted, test data, or another tenant
			}
			$booking = $bookings[ $booking_id ];

			// Defence in depth: the thread exists, but access is re-checked now.
			if ( ! RecipientAccess::can_read_booking( $uid, $booking ) ) {
				continue;
			}
			if ( 0 !== $scope && (int) $booking['staff_id'] !== $scope && ! ( $shares && AssignmentRules::is_unassigned( $booking ) ) ) {
				continue;
			}

			$quote = $quotes[ $booking_id ] ?? null;
			$link  = $links[ $booking_id ] ?? null;
			$step  = NextStep::key( $booking, $quote, $link );

			$needs_assignment = self::needs_assignment( $booking, $step );
			$step             = InboxLanes::step_for( $step, $needs_assignment );
			// To a team member in the shared queue, "nobody assigned" means "free to take", not "assign someone".
			$free_to_take     = $shares && 'assign' === $step;

			$waiting_since = strtotime( (string) ( $booking['created_at'] ?? '' ) . ' UTC' ) ?: $now;
			$age_seconds   = max( 0, $now - $waiting_since );
			$age_days      = (int) floor( $age_seconds / 86400 );
			$lane          = InboxLanes::lane_for( $step, $needs_assignment, $age_days );

			$nap     = (int) ( $naps[ (int) $row['id'] ] ?? 0 );
			$snoozed = $nap > $now;
			if ( $snoozed && InboxLanes::LANE_NEEDS === $lane ) {
				$lane = InboxLanes::LANE_UPDATES; // out of the way until it is due again
			}

			$staff_id = (int) ( $booking['staff_id'] ?? 0 );
			$total    = (int) ( $booking['total_minor'] ?? 0 );
			$paid     = (int) ( $booking['paid_minor'] ?? 0 );
			$currency = (string) ( $booking['currency'] ?? Currency::code() );
			$in_needs = InboxLanes::LANE_NEEDS === $lane;

			$out[] = array(
				'kind'          => 'booking',
				'thread_id'     => (int) $row['id'],
				'booking_id'    => $booking_id,
				'reference'     => (string) $booking['booking_id'],
				'customer'      => (string) ( $booking['customer_name'] ?? '' ),
				'phone'         => (string) ( $booking['customer_phone'] ?? '' ),
				'lane'          => $lane,
				'step'          => $step,
				'status_label'  => $free_to_take ? 'Free to take' : InboxLanes::status_label( $step ),
				'action_label'  => $free_to_take ? 'Open and take it' : InboxLanes::action_label( $step ),
				'tone'          => InboxLanes::tone( $step ),
				'summary'       => self::summary( $booking, $step, $total, $paid, $currency ),
				'amount'        => Currency::format( $total, $currency ),
				'paid'          => Currency::format( $paid, $currency ),
				'outstanding'   => Currency::format( max( 0, $total - $paid ), $currency ),
				'when'          => self::appointment( $booking ),
				'staff_id'      => $staff_id,
				'staff_name'    => $staff_id && isset( $staff[ $staff_id ] ) ? $staff[ $staff_id ] : '',
				'is_mine'       => $staff_id > 0 && isset( $staff[ $staff_id ] ) && (int) ( $staff[ $staff_id . ':user' ] ?? 0 ) === $uid,
				'unread'        => (int) $row['last_event_id'] > (int) $row['read_through_event_id'],
				'age_label'     => $in_needs ? InboxLanes::age_label( $age_seconds ) : self::short_date( (string) $row['updated_at'] ),
				'age_is_late'   => $in_needs && InboxLanes::age_is_late( $age_seconds ),
				'snoozed'       => $snoozed,
				'snoozed_until' => $snoozed ? self::short_date( gmdate( 'Y-m-d H:i:s', $nap ) ) : '',
				'detail_url'    => Scope::detail_url( $booking_id ),
				'target'        => NextStep::target( 'assign' === $step ? 'review' : $step ),
				'sort_at'       => (string) $row['updated_at'],
			);
		}
		return $out;
	}

	/**
	 * A team member's own jobs. The staff map carries the WordPress user id under
	 * a "<id>:user" key so one query answers both the name and "is this mine".
	 */
	private static function staff_names(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT id, name, wordpress_user_id FROM {$wpdb->prefix}hvacb_staff WHERE status = 'active'",
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ]           = (string) $row['name'];
			$out[ (int) $row['id'] . ':user' ] = (int) $row['wordpress_user_id'];
		}
		return $out;
	}

	/** @param int[] $ids */
	private static function bookings_by_id( int $business, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$args = array_merge( array( $business ), $ids );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}hvacb_bookings
			WHERE business_id = %d AND is_test = 0 AND id IN ($in)",
			$args
		), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	/** Open customer issues, as their own lane. */
	private static function issue_rows( int $business ): array {
		$cases = Cases::listing( 50, true );
		$out   = array();
		foreach ( $cases as $case ) {
			if ( 'resolved' === (string) $case['status'] ) {
				continue;
			}
			$out[] = array(
				'kind'          => 'case',
				'case_id'       => (int) $case['id'],
				'thread_id'     => 0,
				'booking_id'    => (int) $case['booking_id'],
				'reference'     => (string) ( $case['booking_reference'] ?? '' ),
				'customer'      => (string) ( $case['customer_name'] ?? '' ),
				'phone'         => '',
				'lane'          => InboxLanes::LANE_ISSUES,
				'step'          => 'issue',
				'status_label'  => ucfirst( str_replace( '_', ' ', (string) $case['status'] ) ),
				'action_label'  => 'Review the issue',
				'tone'          => 'bad',
				'summary'       => ! empty( $case['contact_requested'] )
					? 'The customer asked to be contacted.'
					: 'Reported after the visit.',
				'amount'        => '',
				'paid'          => '',
				'outstanding'   => '',
				'when'          => '',
				'staff_id'      => (int) ( $case['staff_id'] ?? 0 ),
				'staff_name'    => '',
				'is_mine'       => false,
				'unread'        => 'open' === (string) $case['status'],
				'age_label'     => self::short_date( (string) $case['opened_at'] ),
				'age_is_late'   => false,
				'snoozed'       => false,
				'snoozed_until' => '',
				'detail_url'    => Scope::detail_url( (int) $case['booking_id'] ),
				'target'        => '#hvacb-records',
				'sort_at'       => (string) $case['updated_at'],
			);
		}
		return $out;
	}

	/** Work that still has to happen, with nobody on it. */
	private static function needs_assignment( array $booking, string $step ): bool {
		if ( in_array( $step, array( 'closed', 'prepare_quote', 'await_quote', 'convert_quote' ), true ) ) {
			return false;
		}
		if ( ! empty( $booking['is_enquiry'] ) ) {
			return false;
		}
		if ( 'completed' === (string) ( $booking['fulfilment_status'] ?? '' ) ) {
			return false;
		}
		$staff_id = (int) ( $booking['staff_id'] ?? 0 );
		return $staff_id < 1 || 'suggested' === (string) ( $booking['staff_source'] ?? '' );
	}

	/** One line of plain English about what this row is. */
	private static function summary( array $booking, string $step, int $total, int $paid, string $currency ): string {
		if ( 'verify_payment' === $step ) {
			$reported = (int) ( $booking['payment_reported_minor'] ?? 0 );
			$method   = strtoupper( (string) ( $booking['payment_reported_method'] ?? '' ) );
			return sprintf(
				'The customer reported %s%s. Nothing is recorded as received until you confirm it.',
				Currency::format( $reported, $currency ),
				'' !== $method ? ' by ' . $method : ''
			);
		}
		if ( 'remaining_payment' === $step ) {
			return sprintf(
				'%s of %s is received. %s is still outstanding.',
				Currency::format( $paid, $currency ),
				Currency::format( $total, $currency ),
				Currency::format( max( 0, $total - $paid ), $currency )
			);
		}
		if ( 'prepare_quote' === $step ) {
			return 'The customer asked for estimated work. Price the lines and send the quote.';
		}
		if ( 'convert_quote' === $step ) {
			return 'The customer approved the quotation. It still needs an order.';
		}
		if ( 'await_quote' === $step ) {
			return 'The quotation is with the customer.';
		}
		if ( 'recheck' === $step ) {
			return 'The linked order and this booking do not agree. Reconcile them before taking money.';
		}
		if ( 'review_request' === $step ) {
			return 'A new request. Confirming it emails the customer their confirmation.';
		}
		if ( 'assign' === $step ) {
			return 'Confirmed work with nobody on it yet.';
		}
		if ( 'closed' === $step ) {
			return ! empty( $booking['cancelled_at'] ) ? 'Cancelled.' : 'Closed.';
		}
		if ( 'in_progress' === $step ) {
			return 'Someone is on site.';
		}
		return ! empty( $booking['is_enquiry'] ) ? 'An enquiry, not a booked job.' : 'Nothing outstanding.';
	}

	private static function appointment( array $booking ): string {
		$date = (string) ( $booking['appointment_date'] ?? '' );
		if ( '' === $date || '0000-00-00' === $date ) {
			return 'Not scheduled yet';
		}
		$start = (string) ( $booking['appointment_start_time'] ?? '' );
		$stamp = strtotime( $date . ( '' !== $start ? ' ' . $start : '' ) );
		if ( ! $stamp ) {
			return 'Not scheduled yet';
		}
		return '' !== $start
			? date_i18n( 'D j M, g:i a', $stamp )
			: date_i18n( 'D j M', $stamp );
	}

	private static function short_date( string $utc ): string {
		if ( '' === $utc ) {
			return '';
		}
		return get_date_from_gmt( $utc, 'j M, g:i a' );
	}

	/**
	 * Snoozes are per person, so they live in that person's user meta rather
	 * than a column on the shared thread table: no migration, and one team
	 * member putting a job aside never hides it from anyone else.
	 *
	 * @return array<int,int> thread id => unix time it comes back
	 */
	private static function snoozes( int $uid ): array {
		$stored = get_user_meta( $uid, self::SNOOZE_META, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$now   = time();
		$clean = array();
		foreach ( $stored as $thread => $until ) {
			if ( (int) $until > $now ) {
				$clean[ (int) $thread ] = (int) $until;
			}
		}
		// Expired entries are dropped the next time anyone looks.
		if ( count( $clean ) !== count( $stored ) ) {
			if ( $clean ) {
				update_user_meta( $uid, self::SNOOZE_META, $clean );
			} else {
				delete_user_meta( $uid, self::SNOOZE_META );
			}
		}
		return $clean;
	}

	/** The chronological events behind one row, for the detail panel. */
	public static function timeline( int $uid, int $thread_id ): array {
		$detail = NotificationThreads::detail_for( $uid, $thread_id );
		if ( ! $detail ) {
			return array();
		}
		$out = array();
		foreach ( $detail['events'] as $event ) {
			$out[] = array(
				'label' => (string) $event['title'],
				'at'    => self::short_date( (string) $event['occurred_at_utc'] ),
			);
		}
		return $out;
	}

	/**
	 * Put a thread aside for a while. Only the caller's own thread, only a window
	 * from InboxLanes, and the thread's read state is left alone.
	 */
	public static function snooze( int $uid, int $thread_id, int $hours ): bool {
		if ( ! InboxLanes::valid_snooze( $hours ) || $thread_id < 1 ) {
			return false;
		}
		if ( ! self::owns_thread( $uid, $thread_id ) ) {
			return false;
		}
		$stored = get_user_meta( $uid, self::SNOOZE_META, true );
		$stored = is_array( $stored ) ? $stored : array();
		$now    = time();
		foreach ( $stored as $thread => $until ) {
			if ( (int) $until <= $now ) {
				unset( $stored[ $thread ] );
			}
		}
		if ( count( $stored ) >= self::SNOOZE_LIMIT && ! isset( $stored[ $thread_id ] ) ) {
			return false;
		}
		$stored[ $thread_id ] = $now + ( $hours * HOUR_IN_SECONDS );
		return (bool) update_user_meta( $uid, self::SNOOZE_META, $stored );
	}

	/** Bring a thread that was put aside back now. */
	public static function unsnooze( int $uid, int $thread_id ): bool {
		if ( $thread_id < 1 || ! self::owns_thread( $uid, $thread_id ) ) {
			return false;
		}
		$stored = get_user_meta( $uid, self::SNOOZE_META, true );
		if ( ! is_array( $stored ) || ! isset( $stored[ $thread_id ] ) ) {
			return true; // already awake
		}
		unset( $stored[ $thread_id ] );
		if ( $stored ) {
			update_user_meta( $uid, self::SNOOZE_META, $stored );
		} else {
			delete_user_meta( $uid, self::SNOOZE_META );
		}
		return true;
	}

	/** The thread must belong to this recipient before they may act on it. */
	private static function owns_thread( int $uid, int $thread_id ): bool {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal ) {
			return false;
		}
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . self::table( 'threads' ) . '
			WHERE id = %d AND business_id = %d AND recipient_user_id = %d LIMIT 1',
			$thread_id, (int) $principal['business_id'], $uid
		) ) > 0;
	}

	/** Mark every currently authorized thread read in one statement. */
	public static function mark_all_read( int $uid ): int {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal ) {
			return 0;
		}
		global $wpdb;
		$done = $wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::table( 'threads' ) . '
			SET read_through_event_id = GREATEST(read_through_event_id, last_event_id)
			WHERE business_id = %d AND recipient_user_id = %d AND recipient_type = %s
			AND last_event_id > read_through_event_id',
			(int) $principal['business_id'], $uid, (string) $principal['type']
		) );
		return false === $done ? 0 : (int) $done;
	}
}
