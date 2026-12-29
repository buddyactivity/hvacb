<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Starter plans for each kind of business. They are inactive drafts with no price (the price is the service
 * that sells the plan, set in FluentCart), named in the business's own words. Pure.
 */
final class PlanStarters {

	/** industry => list of [ units, valid months, remind every N months (0 = whenever the customer books) ] */
	const SHAPES = array(
		'hvac'           => array( array( 2, 12, 6 ), array( 4, 12, 3 ) ),
		'plumber'        => array( array( 2, 12, 6 ), array( 4, 12, 3 ) ),
		'electrician'    => array( array( 2, 12, 6 ), array( 4, 12, 3 ) ),
		'automotive'     => array( array( 3, 12, 4 ), array( 6, 12, 2 ) ),
		'pest-control'   => array( array( 2, 6, 3 ), array( 4, 12, 3 ) ),
		'salon'          => array( array( 5, 6, 0 ), array( 10, 12, 0 ) ),
		'driving-school' => array( array( 10, 6, 0 ), array( 20, 12, 0 ) ),
		'pet-services'   => array( array( 5, 6, 0 ), array( 12, 12, 1 ) ),
		'lawyer'         => array( array( 3, 6, 0 ), array( 6, 12, 0 ) ),
		'photographer'   => array( array( 2, 12, 0 ), array( 4, 12, 0 ) ),
		'real-estate'    => array( array( 3, 12, 0 ) ),
		'generic'        => array( array( 5, 6, 0 ), array( 2, 12, 6 ) ),
	);

	/**
	 * @param string $industry
	 * @param array  $words plan (singular word), unit (singular unit word)
	 * @return array[] inputs for PlanRules::sanitize(), all inactive
	 */
	public static function for_industry( string $industry, array $words ): array {
		$shapes = self::SHAPES[ $industry ] ?? self::SHAPES['generic'];
		$out    = array();
		foreach ( $shapes as $s ) {
			list( $units, $months, $every ) = $s;
			$visits = $every > 0
				? array( 'mode' => 'reminders', 'type' => 'every', 'every_months' => $every, 'count' => $units )
				: array( 'mode' => 'on_demand' );
			$out[] = array(
				'name' => $units . '-' . $words['unit'] . ' ' . $words['plan'], 'quantity' => $units,
				'validity_mode' => 'months', 'validity_value' => $months, 'start_mode' => 'on_grant', 'active' => 0, 'visits' => $visits, 'redeem' => RedeemRules::preset( $industry ),
			);
		}
		return $out;
	}
}
