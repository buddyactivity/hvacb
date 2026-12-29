<?php
namespace HVACB\Team;

use HVACB\Availability\Intervals;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: cleaning team member forms (weekly hours, time off). Day numbers follow PHP: 0 = Sunday. */
final class TeamRules {
	/** Display order Monday first: day number list. */
	const WEEK_ORDER = array( 1, 2, 3, 4, 5, 6, 0 );
	const STATUSES   = array( 'active', 'inactive' );

	/** "9:00", "09:00", "09:00:00" to "09:00"; null when not a time. */
	public static function time( $v ) {
		if ( ! is_string( $v ) || ! preg_match( '/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim( $v ), $m ) ) {
			return null;
		}
		return ( (int) $m[1] > 23 || (int) $m[2] > 59 ) ? null : sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] );
	}

	public static function minutes( $hhmm ): int {
		$p = explode( ':', (string) $hhmm );
		return ( (int) $p[0] ) * 60 + (int) ( $p[1] ?? 0 );
	}

	public static function clock( int $min ): string {
		return sprintf( '%02d:%02d', intdiv( $min, 60 ), $min % 60 );
	}

	/** The usual week for a new member: Monday to Friday, 09:00 to 18:00. */
	public static function default_week(): array {
		$w = array();
		foreach ( array( 1, 2, 3, 4, 5 ) as $d ) {
			$w[ $d ] = array( array( '09:00', '18:00' ) );
		}
		return $w;
	}

	/**
	 * @param array $in day => list of ['start'=>..,'end'=>..]
	 * @return array day (0-6) => [[ 'HH:MM', 'HH:MM' ], ...] merged, days with no hours left out
	 */
	public static function week( $in ): array {
		$out = array();
		foreach ( (array) $in as $day => $rows ) {
			$day = (int) $day;
			if ( $day < 0 || $day > 6 || ! is_array( $rows ) ) {
				continue;
			}
			$list = array();
			foreach ( $rows as $r ) {
				$s = self::time( $r['start'] ?? ( $r[0] ?? '' ) );
				$e = self::time( $r['end'] ?? ( $r[1] ?? '' ) );
				if ( null !== $s && null !== $e && self::minutes( $e ) > self::minutes( $s ) ) {
					$list[] = array( self::minutes( $s ), self::minutes( $e ) );
				}
			}
			$merged = Intervals::merge( array_slice( $list, 0, 4 ) );
			if ( $merged ) {
				$out[ $day ] = array_map( static function ( $p ) { return array( self::clock( $p[0] ), self::clock( $p[1] ) ); }, $merged );
			}
		}
		ksort( $out );
		return $out;
	}

	/** @return array|null null when the date is not a real date */
	public static function time_off( $in ) {
		$in   = is_array( $in ) ? $in : array();
		$date = (string) ( $in['date'] ?? '' );
		$d    = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $date ) {
			return null;
		}
		$kind = 'extra' === ( $in['kind'] ?? '' ) ? 'extra' : 'off';
		$s    = self::time( (string) ( $in['start'] ?? '' ) );
		$e    = self::time( (string) ( $in['end'] ?? '' ) );
		if ( null === $s || null === $e || self::minutes( $e ) <= self::minutes( $s ) ) {
			if ( 'extra' === $kind ) {
				return null; // extra hours need a start and an end
			}
			$s = $e = null; // whole day off
		}
		return array( 'on_date' => $date, 'kind' => $kind, 'start_time' => $s, 'end_time' => $e, 'note' => mb_substr( trim( (string) ( $in['note'] ?? '' ) ), 0, 191 ) );
	}


	public static function status( $v ): string {
		return in_array( $v, self::STATUSES, true ) ? $v : 'active';
	}
}
