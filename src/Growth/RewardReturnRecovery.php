<?php
namespace HVACB\Growth;

defined( 'ABSPATH' ) || exit;

/**
 * Native-myCred-only recovery for rewards rejected by an owner.
 * No new points ledgers, browser emails, or automatic reward grants.
 */
final class RewardReturnRecovery {
	const HOOK = 'hvacb_reward_point_returns';

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'schedule' ), 105 );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Never retry ambiguous return_verify automatically. */
	public static function run(): void {
		$store = new RedemptionStore();
		foreach ( $store->pending_point_returns( 25 ) as $row ) {
			try {
				\HVACB\Loyalty\Services::issuer()->retry_point_return( (int) $row['id'] );
			} catch ( \Throwable $e ) {
				// Source journaling and points recovery cannot break bookings.
				// Leave the record visibly pending for an owner to investigate.
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'HVACB reward return recovery could not finish.' );
				}
			}
		}
	}
}
