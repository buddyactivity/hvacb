<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || exit;

/** Per-customer MySQL advisory lock for anything that spends points. Works on shared hosting. */
final class CustomerLock {
	/** @return callable fn(int $user_id, callable $work): mixed */
	public static function runner() {
		return function ( $user_id, callable $work ) {
			global $wpdb;
			$name = 'hvacb_cust_' . substr( hash( 'sha256', absint( get_option( 'hvacb_business_id', 1 ) ) . '|' . absint( $user_id ) ), 0, 40 );
			if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
				throw new \RuntimeException( 'customer_busy' );
			}
			try {
				return $work();
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		};
	}
}
