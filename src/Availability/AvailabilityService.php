<?php
namespace HVACB\Availability;

use HVACB\Database\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * Loads schedules, time off and existing bookings from the database and hands
 * them to the pure SlotEngine. One query per table per call, all indexed.
 */
class AvailabilityService {
	/** @var int booking ignored when checking (so a reschedule does not collide with itself) */
	protected $exclude = 0;

	public function excluding( $booking_id ) {
		$c = clone $this;
		$c->exclude = (int) $booking_id;
		return $c;
	}

	const OPTION = 'hvacb_availability';

	/** @return array{step:int,min_notice:int,max_days:int,buffer_before:int,buffer_after:int,daily_limit:int} */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'step'          => max( 5, min( 120, (int) ( $s['step'] ?? 30 ) ) ),
			'min_notice'    => max( 0, (int) ( $s['min_notice'] ?? 120 ) ),
			'max_days'      => max( 0, (int) ( $s['max_days'] ?? 60 ) ),
			'buffer_before' => max( 0, (int) ( $s['buffer_before'] ?? 0 ) ),
			'buffer_after'  => max( 0, (int) ( $s['buffer_after'] ?? 0 ) ),
			'daily_limit'   => max( 0, (int) ( $s['daily_limit'] ?? 0 ) ),
		);
	}

	/**
	 * Free slots for each staff member on a local date.
	 *
	 * @param int[]  $staff_ids
	 * @param int    $duration_min Summed duration of every line in the cart.
	 * @return array<int,array> staff id => slots
	 */
	public function slots_by_staff( array $staff_ids, $date, $duration_min, array $override = array() ) {
		$tz       = wp_timezone();
		$settings = array_merge( self::settings(), $override );
		$dow      = (int) ( new \DateTimeImmutable( $date . ' 00:00:00', $tz ) )->format( 'w' );
		$out      = array();
		foreach ( $staff_ids as $sid ) {
			$sid   = (int) $sid;
			if ( DailyLimit::reached( $this->count_on( $sid, $date, $tz ), $settings['daily_limit'] ) ) {
				$out[ $sid ] = array();
				continue;
			}
			$out[ $sid ] = SlotEngine::slots( array(
				'date'          => $date,
				'tz'            => $tz,
				'windows'       => ScheduleResolver::windows( $this->weekly( $sid, $dow ), $this->overrides( $sid, $date ) ),
				'busy'          => $this->busy( $sid, $date, $tz ),
				'duration'      => $duration_min,
				'step'          => $settings['step'],
				'buffer_before' => $settings['buffer_before'],
				'buffer_after'  => $settings['buffer_after'],
				'min_notice'    => $settings['min_notice'],
				'max_days'      => $settings['max_days'],
				'now'           => time(),
			) );
		}
		return $out;
	}

	/** Bookings that start on this local date (cancelled, failed and test bookings excluded). */
	protected function count_on( $staff_id, $date, \DateTimeZone $tz ) {
		global $wpdb;
		$from = ( new \DateTimeImmutable( $date . ' 00:00:00', $tz ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$to   = ( new \DateTimeImmutable( $date . ' 00:00:00', $tz ) )->modify( '+1 day' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Installer::table( 'bookings' ) . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			" WHERE staff_id = %d AND starts_at_utc >= %s AND starts_at_utc < %s AND is_test = 0 AND cancelled_at IS NULL AND status NOT IN ('failed','cancelled') AND id <> " . (int) $this->exclude,
			$staff_id, $from, $to
		) );
	}

	private function weekly( $staff_id, $dow ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT start_time, end_time FROM ' . Installer::table( 'staff_schedule' ) . ' WHERE staff_id = %d AND day_of_week = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$staff_id, $dow
		), ARRAY_A );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( 'start' => ScheduleResolver::minutes( $r['start_time'] ), 'end' => ScheduleResolver::minutes( $r['end_time'] ) );
		}
		return $out;
	}

	private function overrides( $staff_id, $date ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT kind, start_time, end_time FROM ' . Installer::table( 'staff_time_off' ) . ' WHERE staff_id = %d AND on_date = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$staff_id, $date
		), ARRAY_A );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'kind'  => 'extra' === $r['kind'] ? 'extra' : 'off',
				'start' => null === $r['start_time'] ? null : ScheduleResolver::minutes( $r['start_time'] ),
				'end'   => null === $r['end_time'] ? null : ScheduleResolver::minutes( $r['end_time'] ),
			);
		}
		return $out;
	}

	/** Existing bookings around the date as [fromTs, untilTs], buffers already included in the stored block. */
	protected function busy( $staff_id, $date, \DateTimeZone $tz ) {
		global $wpdb;
		$day_start = ( new \DateTimeImmutable( $date . ' 00:00:00', $tz ) )->modify( '-1 day' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$day_end   = ( new \DateTimeImmutable( $date . ' 00:00:00', $tz ) )->modify( '+2 day' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT blocks_from_utc, blocks_until_utc FROM ' . Installer::table( 'bookings' ) . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			" WHERE staff_id = %d AND blocks_until_utc > %s AND blocks_from_utc < %s AND is_test = 0 AND cancelled_at IS NULL AND status NOT IN ('failed','cancelled') AND id <> " . (int) $this->exclude,
			$staff_id, $day_start, $day_end
		), ARRAY_A );
		$utc = new \DateTimeZone( 'UTC' );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				( new \DateTimeImmutable( $r['blocks_from_utc'], $utc ) )->getTimestamp(),
				( new \DateTimeImmutable( $r['blocks_until_utc'], $utc ) )->getTimestamp(),
			);
		}
		return array_merge( $out, $this->held( $staff_id, $date, $tz ) );
	}

	/** Times held for a customer by a visit suggestion (suggest and confirm), as [fromTs, untilTs] with the usual buffers. */
	protected function held( $staff_id, $date, \DateTimeZone $tz ) {
		global $wpdb;
		$from = ( new \DateTimeImmutable( $date . ' 00:00:00', $tz ) )->modify( '-1 day' )->format( 'Y-m-d' );
		$to   = ( new \DateTimeImmutable( $date . ' 00:00:00', $tz ) )->modify( '+1 day' )->format( 'Y-m-d' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT slot_date, slot_time, duration_min FROM ' . Installer::table( 'visit_offers' ) . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			" WHERE status = 'offered' AND held_until >= %s AND staff_id = %d AND slot_date BETWEEN %s AND %s",
			gmdate( 'Y-m-d H:i:s' ), $staff_id, $from, $to
		), ARRAY_A );
		$set = self::settings();
		$out = array();
		foreach ( (array) $rows as $r ) {
			$start = ( new \DateTimeImmutable( $r['slot_date'] . ' ' . $r['slot_time'] . ':00', $tz ) )->getTimestamp();
			$out[] = array( $start - $set['buffer_before'] * 60, $start + ( (int) $r['duration_min'] + $set['buffer_after'] ) * 60 );
		}
		return $out;
	}
}
