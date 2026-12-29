<?php
/**
 * How much of a booking a plan covers and how many units that spends, across
 * the three redemption bases and the per-use cover cap.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Plans\CoverMath;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Plans\CoverMath' );

function hvacb_plan( array $over = array() ): array {
	return $over + array( 'cover_mode' => 'full', 'cover_value' => 0, 'max_cover_minor' => 0, 'redeem' => array( 'basis' => 'item' ) );
}

function hvacb_line( string $key, int $unit, int $qty, bool $eligible = true ): array {
	return array( 'key' => $key, 'unit_minor' => $unit, 'quantity' => $qty, 'eligible' => $eligible );
}

test( 'full cover pays the whole unit price', function () {
	assert_same( 50000, CoverMath::per_unit( hvacb_plan(), 50000 ) );
} );

test( 'percent cover takes a share and rounds down to whole minor units', function () {
	assert_same( 25000, CoverMath::per_unit( hvacb_plan( array( 'cover_mode' => 'percent', 'cover_value' => 50 ) ), 50000 ) );
	assert_same( 33, CoverMath::per_unit( hvacb_plan( array( 'cover_mode' => 'percent', 'cover_value' => 33 ) ), 100 ) );
	assert_same( 3, CoverMath::per_unit( hvacb_plan( array( 'cover_mode' => 'percent', 'cover_value' => 33 ) ), 10 ), '3.3 rounds down, never up' );
} );

test( 'a percent outside 0-100 is clamped', function () {
	assert_same( 50000, CoverMath::per_unit( hvacb_plan( array( 'cover_mode' => 'percent', 'cover_value' => 500 ) ), 50000 ) );
	assert_same( 0, CoverMath::per_unit( hvacb_plan( array( 'cover_mode' => 'percent', 'cover_value' => -10 ) ), 50000 ) );
} );

test( 'the per-use cap limits the cover', function () {
	assert_same( 20000, CoverMath::per_unit( hvacb_plan( array( 'max_cover_minor' => 20000 ) ), 50000 ) );
	assert_same( 50000, CoverMath::per_unit( hvacb_plan( array( 'max_cover_minor' => 90000 ) ), 50000 ), 'a cap above the price does not inflate it' );
} );

test( 'a negative unit price covers nothing', function () {
	assert_same( 0, CoverMath::per_unit( hvacb_plan(), -500 ) );
} );

test( 'the item basis spends one unit per unit of a line', function () {
	$q = CoverMath::quote( hvacb_plan(), array( hvacb_line( 'a', 50000, 3 ) ), 5 );
	assert_same( 3, $q['units'] );
	assert_same( 150000, $q['cover_minor'] );
} );

test( 'the item basis stops at the balance', function () {
	$q = CoverMath::quote( hvacb_plan(), array( hvacb_line( 'a', 50000, 5 ) ), 2 );
	assert_same( 2, $q['units'] );
	assert_same( 100000, $q['cover_minor'], 'only what the customer has is spent' );
} );

test( 'an empty balance covers nothing', function () {
	$q = CoverMath::quote( hvacb_plan(), array( hvacb_line( 'a', 50000, 3 ) ), 0 );
	assert_same( 0, $q['units'] );
	assert_same( 0, $q['cover_minor'] );
	assert_same( array(), $q['lines'] );
} );

test( 'ineligible, free and zero-quantity lines are skipped', function () {
	$lines = array(
		hvacb_line( 'not-covered', 50000, 1, false ),
		hvacb_line( 'free', 0, 1 ),
		hvacb_line( 'none', 50000, 0 ),
	);
	$q = CoverMath::quote( hvacb_plan(), $lines, 5 );
	assert_same( 0, $q['units'] );
	assert_same( 0, $q['cover_minor'] );
} );

test( 'the most valuable cover is spent first', function () {
	$lines = array( hvacb_line( 'cheap', 10000, 1 ), hvacb_line( 'dear', 90000, 1 ) );
	$q     = CoverMath::quote( hvacb_plan(), $lines, 1 );
	assert_same( 1, $q['units'] );
	assert_same( 90000, $q['cover_minor'], 'one unit must buy the customer the most it can' );
	assert_same( 'dear', $q['lines'][0]['key'] );
} );

test( 'the line basis spends one unit for a whole line whatever its quantity', function () {
	$plan = hvacb_plan( array( 'redeem' => array( 'basis' => 'line' ) ) );
	$q    = CoverMath::quote( $plan, array( hvacb_line( 'a', 50000, 4 ) ), 5 );
	assert_same( 1, $q['units'], 'four units of one line still costs one plan unit' );
	assert_same( 200000, $q['cover_minor'] );
} );

test( 'the line basis spends one unit per line, up to the balance', function () {
	$plan  = hvacb_plan( array( 'redeem' => array( 'basis' => 'line' ) ) );
	$lines = array( hvacb_line( 'a', 50000, 1 ), hvacb_line( 'b', 40000, 1 ), hvacb_line( 'c', 30000, 1 ) );
	$q     = CoverMath::quote( $plan, $lines, 2 );
	assert_same( 2, $q['units'] );
	assert_same( 90000, $q['cover_minor'], 'the two dearest lines' );
} );

test( 'the booking basis covers every eligible line for a single unit', function () {
	$plan  = hvacb_plan( array( 'redeem' => array( 'basis' => 'booking' ) ) );
	$lines = array( hvacb_line( 'a', 50000, 2 ), hvacb_line( 'b', 30000, 1 ) );
	$q     = CoverMath::quote( $plan, $lines, 5 );
	assert_same( 1, $q['units'] );
	assert_same( 130000, $q['cover_minor'] );
	assert_same( 2, count( $q['lines'] ) );
} );

test( 'the booking basis needs at least one unit and at least one line', function () {
	$plan = hvacb_plan( array( 'redeem' => array( 'basis' => 'booking' ) ) );
	assert_same( 0, CoverMath::quote( $plan, array( hvacb_line( 'a', 50000, 1 ) ), 0 )['units'] );
	assert_same( 0, CoverMath::quote( $plan, array(), 5 )['units'] );
} );

test( 'the booking cap is shared across the whole booking, not per line', function () {
	$plan  = hvacb_plan( array( 'max_cover_minor' => 60000, 'redeem' => array( 'basis' => 'booking' ) ) );
	$lines = array( hvacb_line( 'a', 50000, 1 ), hvacb_line( 'b', 50000, 1 ) );
	$q     = CoverMath::quote( $plan, $lines, 5 );
	assert_same( 60000, $q['cover_minor'], 'the cap is spent once over the booking' );
	assert_same( 1, $q['units'] );
} );

test( 'the item cap applies to each unit', function () {
	$plan = hvacb_plan( array( 'max_cover_minor' => 20000 ) );
	$q    = CoverMath::quote( $plan, array( hvacb_line( 'a', 50000, 3 ) ), 5 );
	assert_same( 3, $q['units'] );
	assert_same( 60000, $q['cover_minor'], 'three units at the 20000 cap' );
} );

test( 'cover never exceeds the price of the work', function () {
	$plan  = hvacb_plan( array( 'max_cover_minor' => 999999 ) );
	$lines = array( hvacb_line( 'a', 50000, 1 ) );
	$q     = CoverMath::quote( $plan, $lines, 5 );
	assert_same( 50000, $q['cover_minor'] );
} );

test( 'a customer may choose to spend fewer units', function () {
	$plan = hvacb_plan( array( 'redeem' => array( 'basis' => 'item' ) ) );
	$q    = CoverMath::quote( $plan, array( hvacb_line( 'a', 50000, 4 ) ), 10, 2 );
	assert_same( 2, $q['units'] );
	assert_same( 100000, $q['cover_minor'] );
} );

test( 'the reported lines account for exactly the cover total', function () {
	$plan  = hvacb_plan();
	$lines = array( hvacb_line( 'a', 50000, 2 ), hvacb_line( 'b', 30000, 1 ) );
	$q     = CoverMath::quote( $plan, $lines, 10 );
	$sum   = 0;
	foreach ( $q['lines'] as $l ) {
		$sum += (int) $l['cover_minor'];
	}
	assert_same( $q['cover_minor'], $sum, 'the per-line breakdown must reconcile with the total' );
} );
