<?php
namespace HVACB\Team;

defined( 'ABSPATH' ) || exit;

/**
 * Team additions: a phone number per team member, the services each member can take
 * on, and how a booking came to have its team member. Guarded and idempotent, the same
 * pattern as PaymentSchema (fold into Schema at the next baseline rewrite).
 */
final class TeamSchema {

	const VERSION = 2;
	const OPTION  = 'hvacb_team_schema';

	public static function ensure(): void {
		if ( (int) get_option( self::OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		global $wpdb;
		$staff    = $wpdb->prefix . 'hvacb_staff';
		$bookings = $wpdb->prefix . 'hvacb_bookings';
		$services = $wpdb->prefix . 'hvacb_staff_services';

		if ( ! self::has_column( $staff, 'phone' ) ) {
			$wpdb->query( "ALTER TABLE {$staff} ADD COLUMN phone varchar(32) NOT NULL DEFAULT ''" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		if ( ! self::has_column( $bookings, 'staff_source' ) ) {
			$wpdb->query( "ALTER TABLE {$bookings} ADD COLUMN staff_source varchar(12) NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		if ( ! self::has_column( $bookings, 'started_at' ) ) {
			$wpdb->query( "ALTER TABLE {$bookings} ADD COLUMN started_at datetime NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL -- when the service ACTUALLY started (UTC); completion prompts follow it
		}
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$services} (
			staff_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (staff_id, product_id),
			KEY product_id (product_id)
		) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.PreparedSQL

		if ( self::has_column( $staff, 'phone' ) && self::has_column( $bookings, 'staff_source' ) && self::has_column( $bookings, 'started_at' ) ) {
			update_option( self::OPTION, self::VERSION, true );
		}
	}

	private static function has_column( string $table, string $column ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}
