<?php
namespace HVACB\Loyalty;

use HVACB\Growth\RewardsService;

defined( 'ABSPATH' ) || exit;

/**
 * Optional points expiry, off unless the owner sets a number of days.
 *
 * The rule is inactivity: when a customer has not earned or spent any points for N days, the points
 * they still hold expire. Any new earning or spending starts the clock again. This needs no lot
 * tracking, so it is exact and easy to explain. Each expiry is one myCred entry whose reference id is
 * the time of the customer's last activity, so the same inactivity can never expire twice.
 */
final class PointsExpiry {
	const HOOK = 'hvacb_points_expiry_daily';
	const REF  = 'hvacb_expire';

	public static function register(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:10' ), 'daily', self::HOOK );
		}
		\HVACB\Notifications\ExpiryReminders::register();
	}

	/**
	 * Customers whose last earning or spending was before $max_last (and at or after $min_last when given).
	 *
	 * @return array[] user_id, last (unix time of the last activity), oldest first
	 */
	public static function inactive( int $max_last, int $min_last = 0 ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'myCRED_log';
		$type  = defined( 'MYCRED_DEFAULT_TYPE_KEY' ) ? MYCRED_DEFAULT_TYPE_KEY : 'mycred_default';
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT user_id, MAX(time) AS last FROM {$table}
			 WHERE ctype = %s AND ref LIKE %s AND ref <> %s AND ref NOT LIKE %s AND ref NOT LIKE %s AND ref NOT LIKE %s
			 GROUP BY user_id HAVING MAX(time) < %d AND MAX(time) >= %d ORDER BY MAX(time) ASC LIMIT 200",
			$type, 'hvacb\_%', self::REF, '%undo', '%cancel', 'hvacb\_refund%', $max_last, $min_last
		), ARRAY_A );
		return $rows ?: array();
	}

	/** @return int number of customers whose points expired in this run */
	public static function run( $now = 0 ): int {
		if ( ! RewardsService::enabled() || ! MyCredLedger::available() ) { return 0;
		}
		$days = (int) RewardsService::configuration()['points_expiry_days'];
		if ( $days < 1 ) { return 0;
		}
		$cut    = ( $now ? (int) $now : time() ) - $days * DAY_IN_SECONDS;
		$ledger = Services::ledger();
		$done   = 0;
		foreach ( self::inactive( $cut ) as $r ) {
			$user = (int) $r['user_id'];
			$last = (int) $r['last'];
			if ( $user < 1 || $ledger->has_entry( $user, self::REF, $last ) ) { continue;
			}
			$balance = (int) $ledger->balance( $user );
			if ( $balance < 1 ) { continue;
			}
			if ( $ledger->subtract( $user, $balance, self::REF, $last, 'Points expired after ' . $days . ' days without activity' ) ) {
				$done++;
				do_action( 'hvacb_points_expired', $user, $balance, $last );
			}
		}
		return $done;
	}
}
