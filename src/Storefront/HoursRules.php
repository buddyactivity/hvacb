<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: opening-hours settings and the "open now" question. Hours are off until the owner
 * turns them on, so no business shows made-up hours. Times are "HH:MM" in the site's time zone.
 */
final class HoursRules {
	const DAYS = array( 'mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday' );

	public static function defaults() {
		$days = array();
		foreach ( array_keys( self::DAYS ) as $d ) {
			$days[ $d ] = array( 'closed' => 'sun' === $d ? 1 : 0, 'open' => '09:00', 'close' => '19:00' );
		}
		return array( 'enabled' => 0, 'days' => $days );
	}

	public static function valid_time( $v ) {
		return is_string( $v ) && (bool) preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v );
	}

	/** Clean posted hours on top of the current ones; a bad time keeps the old value. */
	public static function sanitize( $input, array $current ) {
		$out = self::merge( $current );
		if ( ! is_array( $input ) ) {
			return $out;
		}
		$out['enabled'] = empty( $input['enabled'] ) ? 0 : 1;
		foreach ( array_keys( self::DAYS ) as $d ) {
			$row = isset( $input['days'][ $d ] ) && is_array( $input['days'][ $d ] ) ? $input['days'][ $d ] : array();
			$out['days'][ $d ] = array(
				'closed' => empty( $row['closed'] ) ? 0 : 1,
				'open'   => self::valid_time( $row['open'] ?? '' ) ? $row['open'] : $out['days'][ $d ]['open'],
				'close'  => self::valid_time( $row['close'] ?? '' ) ? $row['close'] : $out['days'][ $d ]['close'],
			);
		}
		return $out;
	}

	/** Saved hours completed with defaults, so every day always has a full row. */
	public static function merge( $saved ) {
		$out = self::defaults();
		if ( ! is_array( $saved ) ) {
			return $out;
		}
		$out['enabled'] = empty( $saved['enabled'] ) ? 0 : 1;
		foreach ( array_keys( self::DAYS ) as $d ) {
			$row = isset( $saved['days'][ $d ] ) && is_array( $saved['days'][ $d ] ) ? $saved['days'][ $d ] : array();
			$out['days'][ $d ] = array(
				'closed' => array_key_exists( 'closed', $row ) ? ( empty( $row['closed'] ) ? 0 : 1 ) : $out['days'][ $d ]['closed'],
				'open'   => self::valid_time( $row['open'] ?? '' ) ? $row['open'] : $out['days'][ $d ]['open'],
				'close'  => self::valid_time( $row['close'] ?? '' ) ? $row['close'] : $out['days'][ $d ]['close'],
			);
		}
		return $out;
	}

	public static function minutes( $hhmm ) {
		$p = explode( ':', (string) $hhmm );
		return ( (int) ( $p[0] ?? 0 ) ) * 60 + (int) ( $p[1] ?? 0 );
	}

	/**
	 * @param array  $hours   merged hours
	 * @param string $day_key mon..sun for today
	 * @param int    $minutes minutes since midnight now
	 * @return array{known:bool,open:bool,state:string,time:string}
	 *   state: off | closed_today | open | opens_later | closed_now. `time` is the HH:MM to mention (closing or opening).
	 */
	public static function status( array $hours, $day_key, $minutes ) {
		if ( empty( $hours['enabled'] ) ) {
			return array( 'known' => false, 'open' => false, 'state' => 'off', 'time' => '' );
		}
		$today = $hours['days'][ $day_key ] ?? array( 'closed' => 1 );
		if ( ! empty( $today['closed'] ) ) {
			return array( 'known' => true, 'open' => false, 'state' => 'closed_today', 'time' => '' );
		}
		$open  = self::minutes( $today['open'] );
		$close = self::minutes( $today['close'] );
		// A closing time earlier than the opening time means the shop stays open past midnight.
		$is_open = $close > $open ? ( $minutes >= $open && $minutes < $close ) : ( $minutes >= $open || $minutes < $close );
		if ( $is_open ) {
			return array( 'known' => true, 'open' => true, 'state' => 'open', 'time' => $today['close'] );
		}
		if ( $minutes < $open ) {
			return array( 'known' => true, 'open' => false, 'state' => 'opens_later', 'time' => $today['open'] );
		}
		return array( 'known' => true, 'open' => false, 'state' => 'closed_now', 'time' => '' );
	}
}
