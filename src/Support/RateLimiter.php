<?php
namespace HVACB\Support;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Fixed-window rate limit per IP, kept in hvacb_rate_limit_windows so it works
 * on shared hosting without an object cache. The window and decision are pure.
 */
final class RateLimiter {

	/** Email-code buckets that a front desk uses heavily: team members get their own, larger allowance. */
	private const TEAM_BUCKETS = array( 'otp' => 12, 'otp_verify' => 10 );

	/** Start of the window containing $ts, as a UTC datetime string. */
	public static function window_start( int $ts, int $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', $ts - ( $ts % max( 1, $seconds ) ) );
	}

	public static function allowed( int $attempts_after_this_hit, int $limit ): bool {
		return $attempts_after_this_hit <= $limit;
	}

	/** Records one hit and says whether the caller may proceed. */
	public static function hit( string $bucket, int $limit, int $seconds ): bool {
		global $wpdb;
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
		// A signed-in team member is counted per account, not per shop IP, so one front desk can serve many customers.
		if ( isset( self::TEAM_BUCKETS[ $bucket ] ) && function_exists( 'is_user_logged_in' ) && is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' ) ) {
			$ip     = 'u' . get_current_user_id();
			$limit *= self::TEAM_BUCKETS[ $bucket ];
		}
		$key   = substr( $bucket . '|' . $ip, 0, 45 );
		$start = self::window_start( time(), $seconds );
		$table = $wpdb->prefix . 'hvacb_rate_limit_windows';
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table} (ip_address, window_start, attempts) VALUES (%s, %s, 1) ON DUPLICATE KEY UPDATE attempts = attempts + 1", $key, $start ) );
		$attempts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT attempts FROM {$table} WHERE ip_address = %s AND window_start = %s", $key, $start ) );
		if ( 0 === wp_rand( 0, 49 ) ) { // housekeeping: drop windows older than a day
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE window_start < %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		}
		return self::allowed( $attempts, $limit );
	}
}
