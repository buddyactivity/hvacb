<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Two booking columns added by the payments step: the way the customer chose to pay, and when an unpaid
 * UPI hold ends. Added in place and checked once per version, so an existing test site needs no reinstall.
 * (To fold into Database\Schema at the next baseline rewrite.)
 */
final class PaymentSchema {
	const VERSION = 1;
	const OPTION  = 'hvacb_payments_schema';

	public static function ensure(): void {
		if ( (int) get_option( self::OPTION, 0 ) === self::VERSION ) {
			return;
		}
		global $wpdb;
		$t = $wpdb->prefix . 'hvacb_bookings';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return; // the installer has not created the tables yet; try again next request
		}
		$have = $wpdb->get_col( "SHOW COLUMNS FROM {$t}", 0 ); // phpcs:ignore WordPress.DB
		if ( ! in_array( 'payment_method', $have, true ) ) {
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN payment_method varchar(20) NOT NULL DEFAULT '' AFTER payment_state" ); // phpcs:ignore WordPress.DB
		}
		if ( ! in_array( 'payment_hold_expires_at', $have, true ) ) {
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN payment_hold_expires_at datetime DEFAULT NULL AFTER payment_review_due_at" ); // phpcs:ignore WordPress.DB
		}
		if ( ! $wpdb->get_var( "SHOW INDEX FROM {$t} WHERE Key_name = 'payment_hold'" ) ) { // phpcs:ignore WordPress.DB
			$wpdb->query( "ALTER TABLE {$t} ADD KEY payment_hold (payment_method,payment_hold_expires_at)" ); // phpcs:ignore WordPress.DB
		}
		$have = $wpdb->get_col( "SHOW COLUMNS FROM {$t}", 0 ); // phpcs:ignore WordPress.DB
		if ( in_array( 'payment_method', $have, true ) && in_array( 'payment_hold_expires_at', $have, true ) ) {
			update_option( self::OPTION, self::VERSION, true );
		} else {
			update_option( 'hvacb_install_error', 'Payment columns could not be added to the bookings table.', false );
		}
	}
}
