<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: how much of a booking a plan covers, and how many units that spends.
 *
 * What one unit covers is the plan's choice (RedeemRules basis):
 *  - item    one unit covers one unit of an eligible line (quantity N spends N units). The original behaviour.
 *  - line    one unit covers a whole eligible line, whatever its quantity.
 *  - booking one unit covers every eligible line in the booking.
 * The plan may also limit the units one booking spends (max_units) and the customer may ask for fewer ($want).
 * Whole minor units, rounded down. The cap "at most per use" applies to one unit (item), one line (line) or the
 * whole booking (booking).
 */
final class CoverMath {

	/** Cover for one unit of a line priced $unit_minor. */
	public static function per_unit( array $rules, $unit_minor, $capped = true ) {
		$unit = max( 0, (int) $unit_minor );
		$full = 'percent' === ( $rules['cover_mode'] ?? 'full' ) ? intdiv( $unit * max( 0, min( 100, (int) $rules['cover_value'] ) ), 100 ) : $unit;
		$cap  = (int) ( $rules['max_cover_minor'] ?? 0 );
		return $capped && $cap > 0 ? min( $full, $cap ) : $full;
	}

	/**
	 * @param array $rules   plan snapshot
	 * @param array $lines   each: key, unit_minor, quantity, eligible (bool)
	 * @param int   $balance units the customer has
	 * @param int   $want    units the customer chose to spend (0 = as many as the plan allows)
	 * @return array{units:int,cover_minor:int,lines:array}
	 */
	public static function quote( array $rules, array $lines, $balance, $want = 0 ) {
		$redeem = RedeemRules::sanitize( $rules['redeem'] ?? array() );
		$basis  = $redeem['basis'];
		$avail  = RedeemRules::allowed_units( $redeem, (int) $balance, (int) $want );
		$cap    = (int) ( $rules['max_cover_minor'] ?? 0 );
		$rows   = array();
		foreach ( $lines as $l ) {
			if ( ! empty( $l['eligible'] ) && (int) $l['unit_minor'] > 0 && (int) $l['quantity'] > 0 ) {
				$rows[] = $l + array( 'each' => self::per_unit( $rules, $l['unit_minor'], 'item' === $basis ) );
			}
		}
		// Most valuable cover first, so the customer gets the most out of each unit; ties keep booking order.
		usort( $rows, static function ( $a, $b ) use ( $basis ) { return $b['each'] * ( 'item' === $basis ? 1 : (int) $b['quantity'] ) <=> $a['each'] * ( 'item' === $basis ? 1 : (int) $a['quantity'] ); } );
		$units = 0;
		$cover = 0;
		$out   = array();

		if ( 'booking' === $basis ) {
			if ( $avail < 1 || ! $rows ) {
				return array( 'units' => 0, 'cover_minor' => 0, 'lines' => array() );
			}
			$room = $cap > 0 ? $cap : PHP_INT_MAX;
			foreach ( $rows as $r ) {
				$line  = (int) $r['each'] * (int) $r['quantity'];
				$take  = min( $line, $room );
				if ( $take < 1 ) {
					continue;
				}
				$room  -= $take;
				$cover += $take;
				$out[] = array( 'key' => $r['key'], 'units' => $take === $line ? (int) $r['quantity'] : 1, 'cover_minor' => $take );
			}
			return array( 'units' => $cover > 0 ? 1 : 0, 'cover_minor' => $cover, 'lines' => $out );
		}

		foreach ( $rows as $r ) {
			if ( $avail < 1 ) {
				break;
			}
			if ( 'line' === $basis ) {
				$line = (int) $r['each'] * (int) $r['quantity'];
				if ( $cap > 0 ) {
					$line = min( $line, $cap );
				}
				if ( $line < 1 ) {
					continue;
				}
				$avail -= 1;
				$units += 1;
				$cover += $line;
				$out[]  = array( 'key' => $r['key'], 'units' => $line === (int) $r['each'] * (int) $r['quantity'] ? (int) $r['quantity'] : 1, 'cover_minor' => $line );
				continue;
			}
			$use = min( (int) $r['quantity'], $avail );
			if ( $use < 1 || $r['each'] < 1 ) {
				continue;
			}
			$avail -= $use;
			$units += $use;
			$cover += $use * $r['each'];
			$out[]  = array( 'key' => $r['key'], 'units' => $use, 'cover_minor' => $use * $r['each'] );
		}
		return array( 'units' => $units, 'cover_minor' => $cover, 'lines' => $out );
	}
}
