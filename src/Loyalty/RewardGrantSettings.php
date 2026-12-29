<?php
/**
 * Owner settings for Give a Reward.
 *
 * @package HVACB
 */

namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || exit;

final class RewardGrantSettings {

	const OPTION = 'hvacb_gift_settings';

	/** @return array{enabled:bool,valid_days:int,adjust_enabled:bool,reveal_days:int,manager_max_points:int,manager_max_value_minor:int,manager_daily:int} */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'enabled'    => ! array_key_exists( 'enabled', $saved ) || ! empty( $saved['enabled'] ),
			'valid_days' => isset( $saved['valid_days'] ) ? max( 1, min( RewardGrantPolicy::MAX_VALID_DAYS, (int) $saved['valid_days'] ) ) : 90,
			'adjust_enabled' => ! empty( $saved['adjust_enabled'] ), // off until the owner turns it on
			'manager_max_points'      => isset( $saved['manager_max_points'] ) ? max( 0, min( RewardGrantPolicy::MAX_POINTS, (int) $saved['manager_max_points'] ) ) : 200,
			'manager_max_value_minor' => isset( $saved['manager_max_value_minor'] ) ? max( 0, min( RewardGrantPolicy::MAX_MINOR, (int) $saved['manager_max_value_minor'] ) ) : \HVACB\Commerce\Money::to_minor( '20', \HVACB\Support\Currency::decimals() ),
			'manager_daily'           => isset( $saved['manager_daily'] ) ? max( 0, min( 100, (int) $saved['manager_daily'] ) ) : 5,
			'reveal_days' => isset( $saved['reveal_days'] ) ? max( 1, min( RewardGrantPolicy::MAX_REVEAL_DAYS, (int) $saved['reveal_days'] ) ) : 30,
		);
	}

	public static function save( array $input ): array {
		$clean = array(
			'enabled'    => ! empty( $input['enabled'] ),
			'valid_days' => max( 1, min( RewardGrantPolicy::MAX_VALID_DAYS, absint( $input['valid_days'] ?? 90 ) ) ),
			'adjust_enabled' => ! empty( $input['adjust_enabled'] ),
			'reveal_days' => max( 1, min( RewardGrantPolicy::MAX_REVEAL_DAYS, absint( $input['reveal_days'] ?? 30 ) ) ),
			'manager_max_points'      => max( 0, min( RewardGrantPolicy::MAX_POINTS, absint( $input['manager_max_points'] ?? 200 ) ) ),
			'manager_max_value_minor' => max( 0, min( RewardGrantPolicy::MAX_MINOR, absint( $input['manager_max_value_minor'] ?? 0 ) ) ),
			'manager_daily'           => max( 0, min( 100, absint( $input['manager_daily'] ?? 5 ) ) ),
		);
		update_option( self::OPTION, $clean, false );
		return $clean;
	}
}
