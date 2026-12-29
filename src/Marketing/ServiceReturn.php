<?php
namespace HVACB\Marketing;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Per-booking changes to the "service is due again" date.
 *
 * The return cycle for each service (in days) is the one already set under Marketing > Smart audiences.
 * This class only lets an owner or manager, for ONE completed visit and ONE service on it, either move the
 * due date or turn the reminder off. The choice is a single row in the booking history table (key
 * return:<booking>:<product>) and is read by AudienceEngine::customer_fields(), so the repeat-service
 * audience and its reminder email follow it. Resetting removes the row and the standard cycle applies again.
 */
final class ServiceReturn {
	const OFF  = 'booking_return_off';
	const DATE = 'booking_return_date';

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_booking_activity';
	}

	public static function cycle_days( int $product ): int {
		$c = AudienceEngine::config();
		return (int) ( $c['cycles'][ $product ] ?? 0 );
	}

	/** @return array<string,array{mode:string,date:string}> keyed "<booking id>:<product id>" */
	public static function overrides( array $booking_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $booking_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results( 'SELECT booking_id, dedupe_key, event_type, message FROM ' . self::table() . " WHERE booking_id IN ({$in}) AND dedupe_key LIKE 'return:%'", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only
		$out  = array();
		foreach ( $rows as $r ) {
			if ( ! preg_match( '/^return:(\d+):(\d+)$/', (string) $r['dedupe_key'], $m ) ) {
				continue;
			}
			$date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $r['message'] ) ? (string) $r['message'] : '';
			if ( self::DATE === $r['event_type'] && '' !== $date ) {
				$out[ $m[1] . ':' . $m[2] ] = array( 'mode' => 'date', 'date' => $date );
			} elseif ( self::OFF === $r['event_type'] ) {
				$out[ $m[1] . ':' . $m[2] ] = array( 'mode' => 'off', 'date' => '' );
			}
		}
		return $out;
	}

	/** The day the visit was done (site date), or ''. */
	public static function done_on( array $b ): string {
		$d = substr( (string) ( $b['completed_at'] ?? '' ), 0, 10 );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) {
			$d = substr( (string) ( $b['appointment_date'] ?? '' ), 0, 10 );
		}
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : '';
	}

	/**
	 * One row per service on the completed visit that has a return cycle.
	 *
	 * @return array<int,array{product_id:int,name:string,days:int,base:string,standard:string,due:string,override:string,state:string,note:string}>
	 */
	public static function rows( array $b ): array {
		global $wpdb;
		if ( 'success' !== (string) ( $b['status'] ?? '' ) || ! empty( $b['is_enquiry'] ) || ! empty( $b['is_test'] ) || 'completed' !== (string) ( $b['fulfilment_status'] ?? '' ) ) {
			return array();
		}
		$base = self::done_on( $b );
		if ( '' === $base ) {
			return array();
		}
		$today = current_time( 'Y-m-d' );
		$over  = self::overrides( array( (int) $b['id'] ) );
		$out   = array();
		$seen  = array();
		foreach ( ( new BookingRepository() )->items( (int) $b['id'] ) as $i ) {
			$pid  = (int) ( $i['product_id'] ?? 0 );
			$days = $pid > 0 ? self::cycle_days( $pid ) : 0;
			if ( $days < 1 || isset( $seen[ $pid ] ) ) {
				continue;
			}
			$seen[ $pid ] = true;
			$standard     = gmdate( 'Y-m-d', strtotime( $base . ' UTC' ) + $days * DAY_IN_SECONDS );
			$o            = $over[ (int) $b['id'] . ':' . $pid ] ?? null;
			$due          = $o && 'date' === $o['mode'] ? $o['date'] : $standard;
			$row          = array( 'product_id' => $pid, 'name' => (string) $i['product_name'], 'days' => $days, 'base' => $base, 'standard' => $standard, 'due' => $due, 'override' => $o ? $o['mode'] : '', 'state' => 'waiting', 'note' => '' );

			// Saved units: work on one AC must not silence the reminder for another.
			$type  = \HVACB\Profiles\ProfileSettings::type();
			$mine  = $type ? array_values( array_filter( \HVACB\Profiles\ProfileStore::units_on( (int) $b['id'], $pid ), static function ( $u ) { return $u > 0; } ) ) : array();
			$total = $mine ? count( \HVACB\Profiles\ProfileStore::owned( (string) $b['customer_email'], $type['key'] ) ) : 0;
			$row['unit'] = $mine ? \HVACB\Profiles\ProfileService::unit_names( (int) $b['id'], $pid ) : '';
			$covers = static function ( array $found ) use ( $mine, $total, $pid ) {
				foreach ( $found as $f ) {
					if ( ! $mine || \HVACB\Profiles\ProfileRules::suppresses( $mine, \HVACB\Profiles\ProfileStore::units_on( (int) $f['id'], $pid ), $total ) ) {
						return $f;
					}
				}
				return null;
			};

			$later = $covers( $wpdb->get_results( $wpdb->prepare(
				'SELECT b.id, b.booking_id FROM ' . $wpdb->prefix . 'hvacb_bookings b JOIN ' . $wpdb->prefix . 'hvacb_booking_items i ON i.booking_id = b.id AND i.business_id = b.business_id '
				. "WHERE b.customer_email = %s AND b.business_id = %d AND b.id <> %d AND i.product_id = %d AND b.is_test = 0 AND b.status = 'success' AND b.fulfilment_status = 'completed' AND b.completed_at > %s ORDER BY b.completed_at DESC LIMIT 20",
				(string) $b['customer_email'], (int) $b['business_id'], (int) $b['id'], $pid, (string) ( $b['completed_at'] ?? '' )
			), ARRAY_A ) ?: array() );
			$next = $covers( $wpdb->get_results( $wpdb->prepare(
				'SELECT b.id, b.appointment_date FROM ' . $wpdb->prefix . 'hvacb_bookings b JOIN ' . $wpdb->prefix . 'hvacb_booking_items i ON i.booking_id = b.id AND i.business_id = b.business_id '
				. "WHERE b.customer_email = %s AND b.business_id = %d AND i.product_id = %d AND b.is_test = 0 AND b.status = 'success' AND b.fulfilment_status NOT IN ('completed','cancelled','no_show','rejected') AND b.appointment_date >= %s ORDER BY b.appointment_date ASC LIMIT 20",
				(string) $b['customer_email'], (int) $b['business_id'], $pid, $today
			), ARRAY_A ) ?: array() );
			if ( $later && ! empty( $later['id'] ) ) {
				$row['state'] = 'later';
				$row['note']  = sprintf( /* translators: %s: booking reference */ __( 'A later visit (%s) restarted this cycle.', 'hvacb' ), (string) $later['booking_id'] );
			} elseif ( $next ) {
				$row['state'] = 'booked';
				$row['note']  = sprintf( /* translators: %s: date */ __( 'Already booked again for %s, so no reminder is needed.', 'hvacb' ), mysql2date( 'j M Y', (string) $next['appointment_date'] ) );
			} elseif ( 'off' === $row['override'] ) {
				$row['state'] = 'off';
				$row['note']  = __( 'Reminder turned off for this service.', 'hvacb' );
			} else {
				$diff = (int) round( ( strtotime( $due . ' UTC' ) - strtotime( $today . ' UTC' ) ) / DAY_IN_SECONDS );
				if ( $diff > 0 ) {
					$row['state'] = 'upcoming';
					$row['note']  = sprintf( /* translators: %d: days */ _n( 'Due in %d day.', 'Due in %d days.', $diff, 'hvacb' ), $diff );
				} elseif ( 0 === $diff ) {
					$row['state'] = 'due';
					$row['note']  = __( 'Due today.', 'hvacb' );
				} else {
					$row['state'] = 'overdue';
					$row['note']  = sprintf( /* translators: %d: days */ _n( 'Overdue by %d day.', 'Overdue by %d days.', abs( $diff ), 'hvacb' ), abs( $diff ) );
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * @param string $mode date | off | reset
	 * @return true|\WP_Error
	 */
	public static function set( array $b, int $product, string $mode, string $date ) {
		global $wpdb;
		$row = null;
		foreach ( self::rows( $b ) as $r ) {
			if ( (int) $r['product_id'] === $product ) {
				$row = $r;
			}
		}
		if ( ! $row ) {
			return new \WP_Error( 'return_none', __( 'This service has no return reminder to change.', 'hvacb' ) );
		}
		if ( 'later' === $row['state'] ) {
			return new \WP_Error( 'return_later', __( 'A later visit already restarted this cycle. Change it on that booking.', 'hvacb' ) );
		}
		$key = 'return:' . (int) $b['id'] . ':' . $product;
		if ( ! in_array( $mode, array( 'date', 'off', 'reset' ), true ) ) {
			return new \WP_Error( 'return_mode', __( 'Unknown choice.', 'hvacb' ) );
		}
		if ( 'date' === $mode ) {
			$ts = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? strtotime( $date . ' UTC' ) : false;
			if ( ! $ts || gmdate( 'Y-m-d', $ts ) !== $date || $date < current_time( 'Y-m-d' ) || $ts > time() + 5 * YEAR_IN_SECONDS ) {
				return new \WP_Error( 'return_date', __( 'Choose a date from today up to five years ahead.', 'hvacb' ) );
			}
		}
		$wpdb->delete( self::table(), array( 'booking_id' => (int) $b['id'], 'dedupe_key' => $key ), array( '%d', '%s' ) );
		if ( 'reset' === $mode ) {
			return true;
		}
		$title = 'off' === $mode ? __( 'Service reminder turned off', 'hvacb' ) : __( 'Service reminder date changed', 'hvacb' );
		$ok    = $wpdb->insert( self::table(), array(
			'business_id' => (int) $b['business_id'], 'dedupe_key' => $key, 'event_type' => 'off' === $mode ? self::OFF : self::DATE,
			'booking_id'  => (int) $b['id'], 'title' => sanitize_text_field( $title . ': ' . $row['name'] ),
			'message'     => 'off' === $mode ? '' : $date, 'created_at' => current_time( 'mysql', true ),
		), array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' ) );
		return $ok ? true : new \WP_Error( 'return_save', __( 'The change could not be saved.', 'hvacb' ) );
	}
}
