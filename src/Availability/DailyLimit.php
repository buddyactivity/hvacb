<?php
namespace HVACB\Availability;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: has a staff member reached the owner's per-day booking limit? 0 means no limit. */
final class DailyLimit {
	public static function reached( $bookings_today, $limit ) {
		return (int) $limit > 0 && (int) $bookings_today >= (int) $limit;
	}
}
