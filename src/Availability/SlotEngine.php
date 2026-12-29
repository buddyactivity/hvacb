<?php
namespace HVACB\Availability;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure slot generation for one staff member on one local date. Uses PHP's own
 * DateTimeZone, so daylight-saving days are handled by the platform: local
 * times that do not exist are skipped, and every comparison is in UTC.
 */
final class SlotEngine {
	/**
	 * @param array $a date (Y-m-d), tz (\DateTimeZone), windows ([[startMin,endMin]]), busy ([[fromTs,untilTs]], buffers included),
	 *                 duration (min), buffer_before, buffer_after, step (min), min_notice (min), now (ts), max_days (0 = no limit)
	 * @return array<int,array{time:string,start_ts:int,end_ts:int}>
	 */
	public static function slots( array $a ) {
		$tz       = $a['tz'];
		$dur      = max( 1, (int) $a['duration'] );
		$step     = max( 1, (int) ( $a['step'] ?? 15 ) );
		$bb       = max( 0, (int) ( $a['buffer_before'] ?? 0 ) ) * 60;
		$ba       = max( 0, (int) ( $a['buffer_after'] ?? 0 ) ) * 60;
		$earliest = (int) $a['now'] + max( 0, (int) ( $a['min_notice'] ?? 0 ) ) * 60;
		$latest   = ! empty( $a['max_days'] ) ? (int) $a['now'] + (int) $a['max_days'] * 86400 : PHP_INT_MAX;
		$midnight = new \DateTimeImmutable( $a['date'] . ' 00:00:00', $tz );
		$out      = array();
		foreach ( Intervals::merge( $a['windows'] ) as $w ) {
			for ( $m = $w[0]; $m + $dur <= $w[1]; $m += $step ) {
				$local = $midnight->setTime( intdiv( $m, 60 ), $m % 60 );
				if ( (int) $local->format( 'H' ) * 60 + (int) $local->format( 'i' ) !== $m ) {
					continue; // this local time does not exist today (clock change)
				}
				$s = $local->getTimestamp();
				$e = $s + $dur * 60;
				if ( $s < $earliest || $s > $latest ) {
					continue;
				}
				if ( self::collides( $s - $bb, $e + $ba, $a['busy'] ) ) {
					continue;
				}
				$out[] = array( 'time' => $local->format( 'H:i' ), 'start_ts' => $s, 'end_ts' => $e );
			}
		}
		return $out;
	}

	private static function collides( $from, $until, array $busy ) {
		foreach ( $busy as $b ) {
			if ( Intervals::overlap( $from, $until, $b[0], $b[1] ) ) {
				return true;
			}
		}
		return false;
	}
}
