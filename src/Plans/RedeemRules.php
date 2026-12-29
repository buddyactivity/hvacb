<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: HOW and WHEN a plan can be used. Same rules for every industry; only the words change (Terminology).
 *
 *  basis       what one unit covers: 'booking' (everything eligible in one booking), 'line' (each service line
 *              once, whatever its quantity) or 'item' (each item of a line, the original behaviour)
 *  max_units   most units one booking may spend (0 = no limit). Not used when the basis is 'booking'.
 *  period_uses / period_days   at most N uses in any run of D days (0 = no limit). A use is one booking.
 *  windows     when a use may take place: up to four rows of ISO weekdays (1 = Monday ... 7 = Sunday) and a
 *              start-time range. Empty means any time. The test is the appointment's START time; a booking
 *              with no appointment is tested at the moment it is made.
 *
 * The point of windows and period limits is the owner's: steer redemptions into quiet hours and days.
 * A held entitlement keeps a snapshot of these rules, so changing a plan never changes what customers hold.
 */
final class RedeemRules {
	const BASIS       = array( 'booking', 'line', 'item' );
	const MAX_WINDOWS = 4;

	public static function defaults(): array {
		return array( 'basis' => 'item', 'max_units' => 0, 'period_uses' => 0, 'period_days' => 1, 'windows' => array() );
	}

	/**
	 * Starting values for a NEW plan, by kind of business. Only a starting point in the editor: nothing is limited
	 * unless the owner chooses to. Jobs and moves are one unit per booking; sessions, items, meals and nights count
	 * each item.
	 */
	public static function preset( string $industry ): array {
		$d    = self::defaults();
		$jobs = array( 'hvac', 'plumber', 'electrician', 'pest-control', 'automotive', 'lawyer', 'real-estate', 'photographer', 'packers-movers' );
		if ( in_array( $industry, $jobs, true ) ) {
			$d['basis'] = 'booking';
		}
		return $d;
	}

	private static function time( $v, $fallback ): string {
		$v = trim( (string) $v );
		return preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ? $v : $fallback;
	}

	/** Clean the posted form (or stored JSON). Anything unusable falls back to "no limit". */
	public static function sanitize( $in ): array {
		$d  = self::defaults();
		$in = is_array( $in ) ? $in : array();
		$basis = in_array( $in['basis'] ?? '', self::BASIS, true ) ? $in['basis'] : $d['basis'];
		$wins  = array();
		// "when" is the editor's radio: anything but "limited" means any time, even if window rows were left filled in.
		$limited = ! isset( $in['when'] ) || 'limited' === $in['when'];
		if ( $limited ) {
			foreach ( array_slice( array_values( (array) ( $in['windows'] ?? array() ) ), 0, self::MAX_WINDOWS ) as $w ) {
				$w    = is_array( $w ) ? $w : array();
				$days = array();
				foreach ( (array) ( $w['days'] ?? array() ) as $day ) {
					$day = (int) $day;
					if ( $day >= 1 && $day <= 7 ) {
						$days[ $day ] = $day;
					}
				}
				if ( ! $days ) {
					continue;
				}
				ksort( $days );
				$from = self::time( $w['from'] ?? '', '00:00' );
				$to   = self::time( $w['to'] ?? '', '23:59' );
				if ( $to < $from ) {
					$to = '23:59'; // a window cannot run past midnight: it ends at the end of that day
				}
				$wins[] = array( 'days' => array_values( $days ), 'from' => $from, 'to' => $to );
			}
		}
		return array(
			'basis'       => $basis,
			'max_units'   => 'booking' === $basis ? 0 : max( 0, min( 999, (int) ( $in['max_units'] ?? 0 ) ) ),
			'period_uses' => max( 0, min( 999, (int) ( $in['period_uses'] ?? 0 ) ) ),
			'period_days' => max( 1, min( 365, (int) ( $in['period_days'] ?? $d['period_days'] ) ) ),
			'windows'     => $wins,
		);
	}


	/** ISO weekday (1-7) of a local date "Y-m-d". */
	public static function weekday( string $ymd ): int {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new \DateTimeZone( 'UTC' ) );
		return $d ? (int) $d->format( 'N' ) : 0;
	}

	/** May a use start on this local date and time ("Y-m-d", "H:i")? No windows means yes. */
	public static function in_window( array $r, string $ymd, string $hm ): bool {
		if ( empty( $r['windows'] ) ) {
			return true;
		}
		$day = self::weekday( $ymd );
		$hm  = substr( $hm, 0, 5 );
		foreach ( $r['windows'] as $w ) {
			if ( in_array( $day, $w['days'], true ) && $hm >= $w['from'] && $hm <= $w['to'] ) {
				return true;
			}
		}
		return false;
	}

	private static function day_no( string $ymd ): int {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new \DateTimeZone( 'UTC' ) );
		return $d ? (int) floor( $d->getTimestamp() / 86400 ) : 0;
	}

	/**
	 * Would one more use on $ymd break "at most N uses in any D days"? $used lists the local dates of earlier uses.
	 * Every run of D days that contains the new date is checked, so a use next week is judged fairly too.
	 */
	public static function period_ok( array $r, string $ymd, array $used ): bool {
		$n = (int) $r['period_uses'];
		if ( $n < 1 ) {
			return true;
		}
		$len = max( 1, (int) $r['period_days'] );
		$at  = self::day_no( $ymd );
		$nos = array_map( array( __CLASS__, 'day_no' ), array_values( array_filter( $used, 'is_string' ) ) );
		for ( $start = $at - $len + 1; $start <= $at; $start++ ) {
			$count = 1;
			foreach ( $nos as $u ) {
				if ( $u >= $start && $u <= $start + $len - 1 ) {
					++$count;
				}
			}
			if ( $count > $n ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Units one booking may spend, from the balance, the plan's per-booking limit and what the customer asked for.
	 * The 'booking' basis always spends one unit.
	 */
	public static function allowed_units( array $r, int $balance, int $want = 0 ): int {
		$left = max( 0, $balance );
		if ( 'booking' === $r['basis'] ) {
			return min( 1, $left );
		}
		if ( (int) $r['max_units'] > 0 ) {
			$left = min( $left, (int) $r['max_units'] );
		}
		return $want > 0 ? min( $left, $want ) : $left;
	}

	/** "Mon-Fri", "Sat, Sun", "Mon, Wed, Fri": runs of three or more days are joined. */
	public static function days_text( array $days, array $names ): string {
		sort( $days );
		$out = array();
		$i   = 0;
		$n   = count( $days );
		while ( $i < $n ) {
			$j = $i;
			while ( $j + 1 < $n && $days[ $j + 1 ] === $days[ $j ] + 1 ) {
				++$j;
			}
			if ( $j - $i >= 2 ) {
				$out[] = $names[ $days[ $i ] ] . "\u{2013}" . $names[ $days[ $j ] ];
			} else {
				for ( $k = $i; $k <= $j; $k++ ) {
					$out[] = $names[ $days[ $k ] ];
				}
			}
			$i = $j + 1;
		}
		return implode( ', ', $out );
	}

	/**
	 * One text per window: "Mon-Fri, 12:00 to 15:00". $fmt turns "HH:MM" into the site's time format.
	 *
	 * @return string[]
	 */
	public static function window_texts( array $r, array $names, callable $fmt, string $all_day = 'any time', string $to_word = 'to' ): array {
		$out = array();
		foreach ( $r['windows'] as $w ) {
			$text = self::days_text( $w['days'], $names );
			if ( '00:00' !== $w['from'] || '23:59' !== $w['to'] ) {
				$text .= ', ' . $fmt( $w['from'] ) . ' ' . $to_word . ' ' . $fmt( $w['to'] );
			}
			$out[] = $text;
		}
		return $out;
	}
}
