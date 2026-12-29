<?php
namespace HVACB\Availability;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: "any available staff" assignment. Fewest bookings that day wins; ties go to the lowest id. */
final class StaffPicker {
	/**
	 * @param int[]            $free_staff_ids Staff free for the whole requested interval
	 * @param array<int,int>   $load           staff id => bookings already that day
	 * @return int 0 when nobody is free
	 */
	public static function pick( array $free_staff_ids, array $load ) {
		if ( ! $free_staff_ids ) {
			return 0;
		}
		sort( $free_staff_ids );
		$best = $free_staff_ids[0];
		foreach ( $free_staff_ids as $id ) {
			if ( ( $load[ $id ] ?? 0 ) < ( $load[ $best ] ?? 0 ) ) {
				$best = $id;
			}
		}
		return (int) $best;
	}

	/** Union of slot times across staff: time => staff ids free then. */
	public static function union( array $slots_by_staff ) {
		$out = array();
		foreach ( $slots_by_staff as $staff_id => $slots ) {
			foreach ( $slots as $s ) {
				$out[ $s['time'] ][] = (int) $staff_id;
			}
		}
		ksort( $out );
		return $out;
	}
}
