<?php
namespace HVACB\Availability;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure interval helpers on [start, end) pairs of integers (minutes or timestamps). */
final class Intervals {
	/** True when [a1,a2) and [b1,b2) share any time. Touching ends do not overlap. */
	public static function overlap( $a1, $a2, $b1, $b2 ) {
		return $a1 < $b2 && $a2 > $b1;
	}

	/** Sorted, merged copy of a list of [start,end] pairs. */
	public static function merge( array $list ) {
		$list = array_values( array_filter( $list, function ( $p ) {
			return $p[1] > $p[0];
		} ) );
		usort( $list, function ( $x, $y ) {
			return $x[0] <=> $y[0];
		} );
		$out = array();
		foreach ( $list as $p ) {
			$last = count( $out ) - 1;
			if ( $last >= 0 && $p[0] <= $out[ $last ][1] ) {
				$out[ $last ][1] = max( $out[ $last ][1], $p[1] );
			} else {
				$out[] = $p;
			}
		}
		return $out;
	}

	/** Remove every range in $cut from every range in $from. */
	public static function subtract( array $from, array $cut ) {
		$result = self::merge( $from );
		foreach ( self::merge( $cut ) as $c ) {
			$next = array();
			foreach ( $result as $r ) {
				if ( ! self::overlap( $r[0], $r[1], $c[0], $c[1] ) ) {
					$next[] = $r;
					continue;
				}
				if ( $r[0] < $c[0] ) {
					$next[] = array( $r[0], $c[0] );
				}
				if ( $r[1] > $c[1] ) {
					$next[] = array( $c[1], $r[1] );
				}
			}
			$result = $next;
		}
		return $result;
	}
}
