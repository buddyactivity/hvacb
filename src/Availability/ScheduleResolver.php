<?php
namespace HVACB\Availability;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the working windows (minutes from local midnight) for one staff member
 * on one date, from the weekly pattern plus that date's overrides.
 */
final class ScheduleResolver {
	/**
	 * @param array $weekly    [{start,end}] windows for that weekday, in minutes
	 * @param array $overrides [{kind:'off'|'extra', start:int|null, end:int|null}] for that date
	 *                         off with no times = whole day off; off with times = a break or time off;
	 *                         extra = an additional window (works even on a normally closed day).
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function windows( array $weekly, array $overrides ) {
		$base = array();
		foreach ( $weekly as $w ) {
			$base[] = array( (int) $w['start'], (int) $w['end'] );
		}
		$cuts = array();
		foreach ( $overrides as $o ) {
			if ( 'off' !== $o['kind'] ) {
				continue;
			}
			if ( null === $o['start'] || null === $o['end'] ) {
				return self::extras( $overrides ) ?: array(); // whole day off, extras still count
			}
			$cuts[] = array( (int) $o['start'], (int) $o['end'] );
		}
		$all = array_merge( Intervals::subtract( $base, $cuts ), self::extras( $overrides ) );
		return Intervals::merge( $all );
	}

	private static function extras( array $overrides ) {
		$out = array();
		foreach ( $overrides as $o ) {
			if ( 'extra' === $o['kind'] && null !== $o['start'] && null !== $o['end'] ) {
				$out[] = array( (int) $o['start'], (int) $o['end'] );
			}
		}
		return Intervals::merge( $out );
	}

	/** "HH:MM[:SS]" to minutes from midnight. */
	public static function minutes( $time ) {
		$p = explode( ':', (string) $time );
		return ( (int) $p[0] ) * 60 + (int) ( $p[1] ?? 0 );
	}
}
