<?php
namespace HVACB\Availability;

defined( 'ABSPATH' ) || exit;

/**
 * MariaDB/MySQL advisory lock (works on shared hosting, no extra services).
 * Scoped to one staff member and one day, so two overlapping bookings that
 * start at different times still queue behind each other. Always release.
 */
final class SlotLock {
	private static function name( $staff_id, $date ) {
		$business = absint( get_option( 'hvacb_business_id', 1 ) ) ?: 1;
		return 'hvacb_day_' . substr( hash( 'sha256', $business . '|' . absint( $staff_id ) . '|' . $date ), 0, 40 );
	}

	/**
	 * Runs $work while holding the lock; the work re-checks availability inside it.
	 *
	 * @return mixed whatever $work returns
	 * @throws \RuntimeException slot_busy when the lock cannot be taken in 5 seconds
	 */
	public static function with( $staff_id, $date, callable $work ) {
		global $wpdb;
		$name = self::name( $staff_id, $date );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			throw new \RuntimeException( 'slot_busy' );
		}
		try {
			return $work();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}
}
