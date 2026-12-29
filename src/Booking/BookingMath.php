<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure arithmetic for a booking: durations, totals and the UTC time window. */
final class BookingMath {

	/** @param array[] $lines each with line_minor, duration_minutes, quantity */
	public static function subtotal( array $lines ): int {
		$sum = 0;
		foreach ( $lines as $l ) { $sum += (int) $l['line_minor'];
		}
		return $sum;
	}

	/** Total service time: every unit of every line takes its duration. */
	public static function duration( array $lines ): int {
		$sum = 0;
		foreach ( $lines as $l ) { $sum += (int) $l['duration_minutes'] * (int) $l['quantity'];
		}
		return $sum;
	}

	/** True when any line is an estimate (final price agreed later). */
	public static function has_estimate( array $lines ): bool {
		foreach ( $lines as $l ) { if ( 'estimate' === ( $l['pricing_mode'] ?? 'fixed' ) ) { return true;
		}
		}
		return false;
	}

	/**
	 * Local date + start time + duration -> stored columns (DST-safe: built in the
	 * business timezone, then converted). blocks_* include the buffers.
	 *
	 * @return array<string,string>
	 */
	public static function window( string $date, string $start, int $duration, \DateTimeZone $tz, int $buffer_before = 0, int $buffer_after = 0 ): array {
		$utc    = new \DateTimeZone( 'UTC' );
		$begin  = new \DateTimeImmutable( "$date $start:00", $tz );
		// Add durations to the UTC instant: elapsed time, so a DST change cannot shift the end.
		$b_utc  = $begin->setTimezone( $utc );
		$e_utc  = $b_utc->modify( "+{$duration} minutes" );
		$end    = $e_utc->setTimezone( $tz );
		$fmt    = 'Y-m-d H:i:s';
		return array(
			'appointment_date'       => $date,
			'appointment_start_time' => $begin->format( 'H:i:s' ),
			'appointment_end_time'   => $end->format( 'H:i:s' ),
			'starts_at_utc'          => $b_utc->format( $fmt ),
			'ends_at_utc'            => $e_utc->format( $fmt ),
			'blocks_from_utc'        => $b_utc->modify( "-{$buffer_before} minutes" )->format( $fmt ),
			'blocks_until_utc'       => $e_utc->modify( "+{$buffer_after} minutes" )->format( $fmt ),
		);
	}

	/** Public booking reference, e.g. BK-20260310-7F3A9C (random part supplied for testing). */
	public static function reference( string $ymd, string $random_hex ): string {
		return 'BK-' . str_replace( '-', '', $ymd ) . '-' . strtoupper( substr( $random_hex, 0, 6 ) );
	}

	/**
	 * Most points a booking may spend, from the owner's limits. All money in minor units.
	 * $pct = share of the subtotal points may cover (0-100), $max_minor 0 = no cap.
	 */
	public static function redeem_cap( int $requested, int $subtotal, int $per_point, int $pct, int $max_minor, int $min_booking ): int {
		if ( $requested < 1 || $per_point < 1 || $subtotal < $min_booking ) { return 0;
		}
		$cap = intdiv( intdiv( $subtotal * max( 0, min( 100, $pct ) ), 100 ), $per_point );
		if ( $max_minor > 0 ) { $cap = min( $cap, intdiv( $max_minor, $per_point ) );
		}
		return max( 0, min( $requested, $cap ) );
	}
}
