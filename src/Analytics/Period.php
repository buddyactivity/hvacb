<?php
namespace HVACB\Analytics;

defined( 'ABSPATH' ) || ( defined( 'HVACB_UNIT' ) && HVACB_UNIT ) || exit;

/**
 * Date ranges for the Owner Dashboard: the presets, the comparison period, and how to group a chart.
 * Pure code: it never reads the database or the clock. Dates are 'Y-m-d' strings in the site's own time zone,
 * and "today" is passed in, so every rule can be tested.
 */
final class Period {
	const PRESETS = array( 'today', 'yesterday', 'l7', 'l30', 'thisMonth', 'lastMonth', 'l3m', 'l6m', 'thisYear', 'lastYear', 'ytd', 'all', 'month', 'year', 'custom' );
	const COMPARE = array( 'prev', 'month', 'yoy', 'custom', 'none' );

	/** @param string $d 'Y-m-d' */
	private static function dt( string $d ): \DateTimeImmutable {
		return new \DateTimeImmutable( $d . ' 00:00:00', new \DateTimeZone( 'UTC' ) );
	}

	public static function valid_date( $d ): bool {
		if ( ! is_string( $d ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) { return false; }
		$p = explode( '-', $d );
		return checkdate( (int) $p[1], (int) $p[2], (int) $p[0] );
	}

	public static function add_days( string $d, int $n ): string {
		return self::dt( $d )->modify( ( $n >= 0 ? '+' : '' ) . $n . ' days' )->format( 'Y-m-d' );
	}

	/** Add months; a day that does not exist in the target month moves to its last day (31 Mar - 1 month = 28 Feb). */
	public static function add_months( string $d, int $n ): string {
		$t   = self::dt( $d );
		$y   = (int) $t->format( 'Y' );
		$m   = (int) $t->format( 'n' ) - 1 + $n;
		$day = (int) $t->format( 'j' );
		$y  += (int) floor( $m / 12 );
		$m   = ( ( $m % 12 ) + 12 ) % 12 + 1;
		$dim = (int) cal_days_in_month( CAL_GREGORIAN, $m, $y );
		return sprintf( '%04d-%02d-%02d', $y, $m, min( $day, $dim ) );
	}

	public static function add_years( string $d, int $n ): string { return self::add_months( $d, 12 * $n ); }
	public static function som( string $d ): string { return substr( $d, 0, 8 ) . '01'; }
	public static function eom( string $d ): string { return self::dt( $d )->format( 'Y-m-t' ); }
	public static function soy( string $d ): string { return substr( $d, 0, 4 ) . '-01-01'; }
	public static function eoy( string $d ): string { return substr( $d, 0, 4 ) . '-12-31'; }

	public static function days( string $s, string $e ): int {
		return (int) round( ( self::dt( $e )->getTimestamp() - self::dt( $s )->getTimestamp() ) / 86400 ) + 1;
	}

	/**
	 * @param array  $q     preset, month (0-11), year, year_only, from, to
	 * @param string $today 'Y-m-d' in the site's time zone
	 * @param string $first earliest date with data, so "All time" starts there
	 * @return array{s:string,e:string,unit:?string,partial:bool,days:int,preset:string}
	 */
	public static function resolve( array $q, string $today, string $first = '' ): array {
		$preset = isset( $q['preset'] ) && in_array( $q['preset'], self::PRESETS, true ) ? $q['preset'] : 'l30';
		$unit   = null;
		switch ( $preset ) {
			case 'today':     $s = $e = $today; break;
			case 'yesterday': $s = $e = self::add_days( $today, -1 ); break;
			case 'l7':        $s = self::add_days( $today, -6 ); $e = $today; break;
			case 'thisMonth': $s = self::som( $today ); $e = $today; $unit = 'month'; break;
			case 'lastMonth': $s = self::som( self::add_months( $today, -1 ) ); $e = self::eom( $s ); $unit = 'month'; break;
			case 'l3m':       $s = self::add_days( self::add_months( $today, -3 ), 1 ); $e = $today; break;
			case 'l6m':       $s = self::add_days( self::add_months( $today, -6 ), 1 ); $e = $today; break;
			case 'thisYear':  $s = self::soy( $today ); $e = $today; $unit = 'year'; break;
			case 'lastYear':  $s = self::soy( self::add_years( $today, -1 ) ); $e = self::eoy( $s ); $unit = 'year'; break;
			case 'ytd':       $s = self::soy( $today ); $e = $today; $unit = 'year'; break;
			case 'all':       $s = self::valid_date( $first ) ? min( $first, $today ) : $today; $e = $today; break;
			case 'month':
				$y = isset( $q['year'] ) ? (int) $q['year'] : (int) substr( $today, 0, 4 );
				$m = isset( $q['month'] ) ? max( 0, min( 11, (int) $q['month'] ) ) : (int) substr( $today, 5, 2 ) - 1;
				$s = sprintf( '%04d-%02d-01', max( 2000, min( 2100, $y ) ), $m + 1 ); $e = min( self::eom( $s ), $today ); $unit = 'month';
				break;
			case 'year':
				$y = isset( $q['year_only'] ) ? max( 2000, min( 2100, (int) $q['year_only'] ) ) : (int) substr( $today, 0, 4 );
				$s = $y . '-01-01'; $e = min( $y . '-12-31', $today ); $unit = 'year';
				break;
			case 'custom':
				$s = isset( $q['from'] ) && self::valid_date( $q['from'] ) ? $q['from'] : self::add_days( $today, -29 );
				$e = isset( $q['to'] ) && self::valid_date( $q['to'] ) ? $q['to'] : $today;
				if ( $e < $s ) { $t = $s; $s = $e; $e = $t; }
				break;
			case 'l30':
			default:          $s = self::add_days( $today, -29 ); $e = $today;
		}
		if ( $e > $today ) { $e = $today; }
		if ( $s > $e ) { $s = $e; }
		// Year to date stops yesterday, as the design says; if today is 1 Jan it is just that day.
		if ( 'ytd' === $preset && $e > $s ) { $e = self::add_days( $today, -1 ); }
		$partial = ( 'month' === $unit && $e < self::eom( $s ) ) || ( 'year' === $unit && $e < self::eoy( $s ) && 'ytd' !== $preset );
		if ( 'ytd' === $preset ) { $partial = true; }
		return array( 's' => $s, 'e' => $e, 'unit' => $unit, 'partial' => $partial, 'days' => self::days( $s, $e ), 'preset' => $preset );
	}

	/**
	 * The period to compare with, or null for none. An unfinished month or year is compared with the same
	 * number of days of the one before, so a half month is never set against a whole one.
	 *
	 * @return array{s:string,e:string,days:int,name:string}|null
	 */
	public static function compare( array $p, string $mode, string $cs = '', string $ce = '' ): ?array {
		if ( 'none' === $mode || ! in_array( $mode, self::COMPARE, true ) ) { return null; }
		$L = $p['days'];
		switch ( $mode ) {
			case 'prev':
				if ( 'month' === $p['unit'] ) {
					$s = self::add_months( self::som( $p['s'] ), -1 );
					$e = $p['partial'] ? min( self::add_days( $s, $L - 1 ), self::eom( $s ) ) : self::eom( $s );
					$name = $p['partial'] ? 'previous month, same days' : 'previous month';
				} elseif ( 'year' === $p['unit'] ) {
					$s = self::add_years( self::soy( $p['s'] ), -1 );
					$e = $p['partial'] ? self::add_days( $s, $L - 1 ) : self::eoy( $s );
					$name = $p['partial'] ? 'previous year, same days' : 'previous year';
				} else {
					$s = self::add_days( $p['s'], -$L ); $e = self::add_days( $p['s'], -1 ); $name = 'previous period';
				}
				break;
			case 'month':
				$s = self::add_months( $p['s'], -1 );
				$e = ( 'month' === $p['unit'] && ! $p['partial'] ) ? self::eom( $s ) : self::add_months( $p['e'], -1 );
				$name = 'previous month';
				break;
			case 'yoy':
				$s = self::add_years( $p['s'], -1 ); $e = self::add_years( $p['e'], -1 ); $name = 'same period last year';
				break;
			default:
				$s = self::valid_date( $cs ) ? $cs : self::add_days( $p['s'], -$L );
				$e = self::valid_date( $ce ) ? $ce : self::add_days( $p['s'], -1 );
				if ( $e < $s ) { $t = $s; $s = $e; $e = $t; }
				$name = 'custom period';
		}
		return array( 's' => $s, 'e' => $e, 'days' => self::days( $s, $e ), 'name' => $name );
	}

	/** Chart grouping: day, week, month or year. $pref 'auto' lets the length of the range decide. */
	public static function gran_for( int $span, string $pref = 'auto' ): string {
		if ( in_array( $pref, array( 'day', 'week', 'month', 'year' ), true ) ) { return $pref; }
		if ( $span <= 14 ) { return 'day'; }
		if ( $span <= 100 ) { return 'week'; }
		if ( $span <= 1100 ) { return 'month'; }
		return 'year';
	}

	/** @return array<int,array{0:string,1:string}> [start, end] of each bar. Weeks are 7-day blocks from the start, so bars are equal. */
	public static function buckets( string $s, string $e, string $gran ): array {
		$out = array(); $cur = $s; $guard = 0;
		while ( $cur <= $e && ++$guard < 4000 ) {
			if ( 'day' === $gran ) { $end = $cur; }
			elseif ( 'week' === $gran ) { $end = min( $e, self::add_days( $cur, 6 ) ); }
			elseif ( 'month' === $gran ) { $end = min( $e, self::eom( $cur ) ); }
			else { $end = min( $e, self::eoy( $cur ) ); }
			$out[] = array( $cur, $end );
			$cur   = self::add_days( $end, 1 );
		}
		return $out;
	}
}
