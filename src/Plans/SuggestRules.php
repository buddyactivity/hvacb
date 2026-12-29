<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: choosing the times to suggest for a due visit ("suggest and confirm").
 * Dates are local 'Y-m-d', times 'HH:MM'. Nothing here reads the database or the clock.
 */
final class SuggestRules {
	const MAX_SCAN_DAYS = 45;

	/**
	 * The dates to look at: from the due date (or tomorrow when that has passed) to the end of the window,
	 * never more than MAX_SCAN_DAYS. Null when nothing is left to offer.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function range( string $today, string $due_on, string $window_ends_on ): ?array {
		$tomorrow = self::add( $today, 1 );
		$start    = $due_on > $tomorrow ? $due_on : $tomorrow;
		$end      = $window_ends_on;
		$cap      = self::add( $start, self::MAX_SCAN_DAYS - 1 );
		if ( $end > $cap ) {
			$end = $cap;
		}
		return $start > $end ? null : array( $start, $end );
	}

	/**
	 * Pick up to $count slots, one per day, earliest days first. Within a day, the time closest to the
	 * preferred time wins (earlier on a tie). Nothing is picked from a day with no free slot.
	 *
	 * @param array $days   [{date, slots:[{time, staff_id}]}] in date order
	 * @param string $prefer HH:MM the customer usually books at, or ''
	 * @return array [{date, time, staff_id}]
	 */
	public static function pick( array $days, int $count, string $prefer = '' ): array {
		$want = '' !== $prefer ? self::minutes( $prefer ) : 600; // 10:00 when we know nothing
		$out  = array();
		foreach ( $days as $day ) {
			if ( count( $out ) >= $count ) {
				break;
			}
			$best = null;
			foreach ( (array) ( $day['slots'] ?? array() ) as $s ) {
				$gap = abs( self::minutes( $s['time'] ) - $want );
				if ( null === $best || $gap < $best['gap'] || ( $gap === $best['gap'] && $s['time'] < $best['time'] ) ) {
					$best = array( 'gap' => $gap, 'time' => $s['time'], 'staff_id' => (int) $s['staff_id'] );
				}
			}
			if ( $best ) {
				$out[] = array( 'date' => $day['date'], 'time' => $best['time'], 'staff_id' => $best['staff_id'] );
			}
		}
		return $out;
	}

	/** Free staff for one time, the preferred person first, otherwise the lowest id. 0 when nobody. */
	public static function staff_for( array $free_ids, int $preferred ): int {
		if ( ! $free_ids ) {
			return 0;
		}
		sort( $free_ids );
		return in_array( $preferred, $free_ids, true ) ? $preferred : (int) $free_ids[0];
	}

	/** An offer can still be taken: held, and the hold has not run out. */
	public static function open( string $status, string $held_until_utc, string $now_utc ): bool {
		return 'offered' === $status && $held_until_utc >= $now_utc;
	}

	/** Date and time as a person reads them: "Tue 9 Dec, 10:00". */
	public static function label( string $date, string $time, string $locale_day_format = 'D j M' ): string {
		return date( $locale_day_format, strtotime( $date . ' 12:00:00' ) ) . ', ' . $time;
	}

	private static function minutes( string $hhmm ): int {
		$p = explode( ':', $hhmm );
		return ( (int) $p[0] ) * 60 + (int) ( $p[1] ?? 0 );
	}

	private static function add( string $ymd, int $days ): string {
		return ( new \DateTimeImmutable( $ymd ) )->modify( ( $days < 0 ? '' : '+' ) . $days . ' days' )->format( 'Y-m-d' );
	}
}
