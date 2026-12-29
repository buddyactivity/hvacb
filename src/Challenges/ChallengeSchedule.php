<?php
/**
 * Challenges: when a round starts, ends and stops accepting payments. Pure date maths, no WordPress.
 *
 * Every window is half-open, [start, end), in UTC seconds, built from LOCAL calendar midnights in the
 * business timezone, so a daily window is 23 or 25 hours long across a clock change and a month is
 * never counted as 30 x 86400 seconds. Rounds start on calendar boundaries (Monday, the 1st, 1 Jan...)
 * and never begin before the anchor date, so nothing is enrolled retroactively.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class ChallengeSchedule {
	const RECURRENCES = array( 'once', 'daily', 'weekly', 'monthly', 'quarterly', 'yearly' );
	const MAX_GRACE   = 30;
	const MAX_SCAN    = 5000;

	public static function timezone( string $name ): ?\DateTimeZone {
		try {
			return '' === $name ? null : new \DateTimeZone( $name );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/** A strict Y-m-d date (no rollover such as 2026-02-31), or null. */
	private static function date( string $ymd ): ?\DateTimeImmutable {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new \DateTimeZone( 'UTC' ) );
		return $d && $d->format( 'Y-m-d' ) === $ymd ? $d : null;
	}

	public static function clamp_grace( int $days ): int {
		return max( 0, min( self::MAX_GRACE, $days ) );
	}

	/** The first calendar boundary on or after $ymd for this recurrence (a Y-m-d local date), or '' when invalid. */
	public static function first_start( string $recurrence, string $ymd ): string {
		$d = self::date( $ymd );
		if ( ! $d || ! in_array( $recurrence, self::RECURRENCES, true ) ) {
			return '';
		}
		switch ( $recurrence ) {
			case 'once':
			case 'daily':
				return $d->format( 'Y-m-d' );
			case 'weekly':
				$off = ( 8 - (int) $d->format( 'N' ) ) % 7; // days to the next Monday; 0 on a Monday.
				return $d->modify( '+' . $off . ' days' )->format( 'Y-m-d' );
			case 'monthly':
				return '01' === $d->format( 'd' ) ? $ymd : $d->modify( 'first day of next month' )->format( 'Y-m-d' );
			case 'quarterly':
				$m = (int) $d->format( 'n' );
				if ( '01' === $d->format( 'd' ) && 1 === $m % 3 ) {
					return $ymd;
				}
				$add = 3 - ( ( $m - 1 ) % 3 );
				return $d->modify( 'first day of this month' )->modify( '+' . $add . ' months' )->format( 'Y-m-d' );
			default: // yearly.
				return '01-01' === $d->format( 'm-d' ) ? $ymd : ( (int) $d->format( 'Y' ) + 1 ) . '-01-01';
		}
	}

	/** Local start date of occurrence $n (0-based) given the first start. */
	private static function start_of( string $recurrence, string $first, int $n ): string {
		$d = self::date( $first );
		switch ( $recurrence ) {
			case 'daily':
				return $d->modify( '+' . $n . ' days' )->format( 'Y-m-d' );
			case 'weekly':
				return $d->modify( '+' . ( 7 * $n ) . ' days' )->format( 'Y-m-d' );
			case 'monthly':
				return $d->modify( '+' . $n . ' months' )->format( 'Y-m-d' );
			case 'quarterly':
				return $d->modify( '+' . ( 3 * $n ) . ' months' )->format( 'Y-m-d' );
			case 'yearly':
				return $d->modify( '+' . $n . ' years' )->format( 'Y-m-d' );
			default:
				return $first;
		}
	}

	/** Local date the period ends (exclusive). */
	private static function end_of( string $recurrence, string $start ): string {
		$d = self::date( $start );
		$step = array( 'daily' => '+1 day', 'weekly' => '+7 days', 'monthly' => '+1 month', 'quarterly' => '+3 months', 'yearly' => '+1 year' );
		return $d->modify( $step[ $recurrence ] )->format( 'Y-m-d' );
	}

	private static function midnight( string $ymd, \DateTimeZone $tz ): int {
		return \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, $tz )->getTimestamp();
	}

	/**
	 * One round.
	 *
	 * @param string $once_end_date For "once": the LAST local day included (inclusive). Ignored otherwise.
	 * @return array{key:string,start_ts:int,end_ts:int,cutoff_ts:int,start_local:string,end_local:string,grace_days:int}|null
	 */
	public static function round( string $recurrence, string $tz_name, string $anchor, int $n, string $once_end_date = '', int $grace_days = 7 ): ?array {
		$tz    = self::timezone( $tz_name );
		$first = self::first_start( $recurrence, $anchor );
		if ( ! $tz || '' === $first || $n < 0 ) {
			return null;
		}
		if ( 'once' === $recurrence ) {
			$last = self::date( $once_end_date );
			if ( 0 !== $n || ! $last || $last < self::date( $first ) ) {
				return null;
			}
			$start = $first;
			$end   = $last->modify( '+1 day' )->format( 'Y-m-d' ); // inclusive last day becomes the next local midnight.
		} else {
			$start = self::start_of( $recurrence, $first, $n );
			$end   = self::end_of( $recurrence, $start );
		}
		$grace   = self::clamp_grace( $grace_days );
		$end_ts  = self::midnight( $end, $tz );
		$end_dt  = ( new \DateTimeImmutable( '@' . $end_ts ) )->setTimezone( $tz );
		return array(
			'key'         => $recurrence . ':' . $start,
			'start_ts'    => self::midnight( $start, $tz ),
			'end_ts'      => $end_ts,
			'cutoff_ts'   => $grace > 0 ? $end_dt->modify( '+' . $grace . ' days' )->getTimestamp() : $end_ts,
			'start_local' => $start,
			'end_local'   => $end,
			'grace_days'  => $grace,
		);
	}

	/** The next few rounds, for the preview. @return array[] */
	public static function preview( string $recurrence, string $tz_name, string $anchor, int $count = 3, string $once_end_date = '', int $grace_days = 7 ): array {
		$out = array();
		for ( $n = 0; $n < max( 1, min( 12, $count ) ); $n++ ) {
			$r = self::round( $recurrence, $tz_name, $anchor, $n, $once_end_date, $grace_days );
			if ( ! $r ) {
				break;
			}
			$out[] = $r;
		}
		return $out;
	}

	/** Index of the latest round that has started by $now_ts, or -1 when none has. Bounded. */
	public static function latest_started( string $recurrence, string $tz_name, string $anchor, int $now_ts, string $once_end_date = '', int $grace_days = 7 ): int {
		$last = -1;
		$max  = 'once' === $recurrence ? 1 : self::MAX_SCAN;
		for ( $n = 0; $n < $max; $n++ ) {
			$r = self::round( $recurrence, $tz_name, $anchor, $n, $once_end_date, $grace_days );
			if ( ! $r || $r['start_ts'] > $now_ts ) {
				break;
			}
			$last = $n;
		}
		return $last;
	}

	/** scheduled, open, grace or finalizing, by the clock alone. */
	public static function phase( array $round, int $now_ts ): string {
		if ( $now_ts < $round['start_ts'] ) {
			return 'scheduled';
		}
		if ( $now_ts < $round['end_ts'] ) {
			return 'open';
		}
		return $now_ts < $round['cutoff_ts'] ? 'grace' : 'finalizing';
	}

	/** New orders are accepted while start <= created < end. */
	public static function in_intake( int $ts, array $round ): bool {
		return $ts >= $round['start_ts'] && $ts < $round['end_ts'];
	}

	/** Completion and payment must happen strictly before the cutoff. */
	public static function before_cutoff( int $ts, array $round ): bool {
		return $ts < $round['cutoff_ts'];
	}
}
