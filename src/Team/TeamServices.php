<?php
namespace HVACB\Team;

defined( 'ABSPATH' ) || exit;

/** The services a team member takes on. No rows = every service. */
final class TeamServices {

	/** @return int[] */
	public static function for_staff( int $staff_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}hvacb_staff_services WHERE staff_id = %d ORDER BY product_id", $staff_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Replace the list; an empty list means "all services". */
	public static function save( int $staff_id, array $product_ids ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'hvacb_staff_services';
		$wpdb->delete( $table, array( 'staff_id' => $staff_id ) );
		foreach ( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) as $pid ) {
			$wpdb->insert( $table, array( 'staff_id' => $staff_id, 'product_id' => $pid ) );
		}
	}

	/** Short text for the team list: "All services" or "3 services". */
	public static function summary( int $staff_id ): string {
		$n = count( self::for_staff( $staff_id ) );
		/* translators: %d: number of services */
		return $n ? sprintf( _n( '%d service', '%d services', $n, 'hvacb' ), $n ) : __( 'All services', 'hvacb' );
	}
}
