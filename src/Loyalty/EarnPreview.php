<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's earning rule, handed to the booking sheet so it can show "+N points" under the cart before
 * the customer is verified. The sheet only previews; points are awarded by the server when the order settles.
 * Percentage mode matches PointsMath::earned_percent (percent of the amount paid, tax excluded, whole points).
 *
 * A booking that sells a plan (a service that grants a Service Plan) earns no regular points unless the owner
 * allowed it, so the sheet is told which variations those are and hides the points line when one is in the cart.
 */
final class EarnPreview {

	public static function client_config(): array {
		if ( ! \HVACB\Growth\RewardsService::enabled() ) {
			return array( 'enabled' => false );
		}
		$c = \HVACB\Growth\RewardsService::configuration();
		return array(
			'enabled'    => true,
			'mode'       => (string) $c['earning_mode'],
			'percent'    => (float) $c['earning_percentage'],
			'fixed'      => (int) $c['booking_points'],
			'variations' => array_map( 'intval', (array) $c['earning_variations'] ),
			'planVariations' => self::plan_variations(),
			'word'       => strtolower( \HVACB\Growth\RewardsService::point_label( 2 ) ),
			'wordOne'    => strtolower( \HVACB\Growth\RewardsService::point_label( 1 ) ),
		);
	}

	/** Variation ids of services that grant an active plan; empty when plans may earn points or none exist. */
	private static function plan_variations(): array {
		if ( \HVACB\Growth\RewardsService::plan_purchase_points() ) {
			return array();
		}
		global $wpdb;
		$p   = $wpdb->prefix;
		$ids = $wpdb->get_col(
			"SELECT DISTINCT v.id FROM {$p}fct_product_variations v
			 JOIN {$p}hvacb_plan_services s ON s.ref_id = v.post_id AND s.role = 'grant' AND s.ref_type = 'service'
			 JOIN {$p}hvacb_plans pl ON pl.id = s.plan_id AND pl.active = 1"
		);
		return array_values( array_map( 'intval', (array) $ids ) );
	}
}
