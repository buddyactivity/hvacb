<?php
/**
 * Who a booking may be given to: service eligibility, load balancing, the
 * customer's usual team member, and how the choice is recorded.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Team\AssignmentRules;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Team\AssignmentRules' );

test( 'an unrestricted team member can do anything', function () {
	assert_same( array( 7 ), AssignmentRules::eligible( array( 7 ), array(), array( 101, 102 ) ) );
	assert_same( array( 7 ), AssignmentRules::eligible( array( 7 ), array( 7 => array() ), array( 101 ) ), 'an empty restriction list is no restriction' );
} );

test( 'a restricted team member needs every service in the cart', function () {
	$limits = array( 7 => array( 101, 102 ) );
	assert_same( array( 7 ), AssignmentRules::eligible( array( 7 ), $limits, array( 101 ) ) );
	assert_same( array( 7 ), AssignmentRules::eligible( array( 7 ), $limits, array( 101, 102 ) ) );
	assert_same( array(), AssignmentRules::eligible( array( 7 ), $limits, array( 101, 103 ) ), 'one service they cannot do rules them out' );
} );

test( 'eligible keeps only the people who qualify', function () {
	$limits = array( 1 => array( 101 ), 2 => array( 101, 102 ), 3 => array( 999 ) );
	assert_same( array( 1, 2 ), AssignmentRules::eligible( array( 1, 2, 3 ), $limits, array( 101 ) ) );
} );

test( 'eligible tolerates duplicate and non-integer product ids', function () {
	$limits = array( 7 => array( 101 ) );
	assert_same( array( 7 ), AssignmentRules::eligible( array( 7 ), $limits, array( '101', 101, 101 ) ) );
} );

test( 'order_by_load puts the least busy person first', function () {
	assert_same( array( 3, 1, 2 ), AssignmentRules::order_by_load( array( 1, 2, 3 ), array( 1 => 4, 2 => 9, 3 => 0 ) ) );
} );

test( 'order_by_load breaks a tie on the lowest id, so the order is stable', function () {
	assert_same( array( 1, 2, 3 ), AssignmentRules::order_by_load( array( 3, 1, 2 ), array( 1 => 2, 2 => 2, 3 => 2 ) ) );
} );

test( 'order_by_load treats an unlisted person as idle', function () {
	assert_same( array( 9, 1 ), AssignmentRules::order_by_load( array( 1, 9 ), array( 1 => 5 ) ) );
} );

test( 'prefer moves the usual team member to the front', function () {
	assert_same( array( 3, 1, 2 ), AssignmentRules::prefer( array( 1, 2, 3 ), 3 ) );
} );

test( 'prefer keeps everyone else in order, so the next candidate is unchanged', function () {
	assert_same( array( 2, 1, 3, 4 ), AssignmentRules::prefer( array( 1, 2, 3, 4 ), 2 ) );
} );

test( 'prefer ignores a usual member who is not a candidate', function () {
	assert_same( array( 1, 2 ), AssignmentRules::prefer( array( 1, 2 ), 99 ), 'someone unavailable must not be forced in' );
	assert_same( array( 1, 2 ), AssignmentRules::prefer( array( 1, 2 ), 0 ), 'nobody usual' );
} );

test( 'prefer never duplicates the preferred member', function () {
	$out = AssignmentRules::prefer( array( 1, 2, 3 ), 2 );
	assert_same( 3, count( $out ) );
	assert_same( 1, count( array_keys( $out, 2, true ) ) );
} );

test( 'a booking with nobody on it is unassigned', function () {
	assert_true( AssignmentRules::is_unassigned( array( 'staff_id' => 0 ) ) );
	assert_true( AssignmentRules::is_unassigned( array() ) );
} );

test( 'a merely suggested team member still counts as unassigned', function () {
	assert_true( AssignmentRules::is_unassigned( array( 'staff_id' => 5, 'staff_source' => 'suggested' ) ), 'a held slot is not a taken job' );
} );

test( 'a real assignment is not unassigned', function () {
	assert_false( AssignmentRules::is_unassigned( array( 'staff_id' => 5, 'staff_source' => 'auto' ) ) );
	assert_false( AssignmentRules::is_unassigned( array( 'staff_id' => 5, 'staff_source' => 'staff' ) ) );
} );

test( 'a staff-entered booking always records staff as the source', function () {
	foreach ( AssignmentRules::modes() as $mode ) {
		assert_same( 'staff', AssignmentRules::source( $mode, true, true ), $mode );
		assert_same( 'staff', AssignmentRules::source( $mode, true, false ), $mode . ' without a choice' );
	}
} );

test( 'a customer choosing in customer mode is recorded as customer', function () {
	assert_same( 'customer', AssignmentRules::source( AssignmentRules::CUSTOMER, false, true ) );
	assert_same( 'auto', AssignmentRules::source( AssignmentRules::CUSTOMER, false, false ), 'customer mode with no choice falls back to automatic' );
} );

test( 'owner mode records owner, and everything else automatic', function () {
	assert_same( 'owner', AssignmentRules::source( AssignmentRules::OWNER, false, false ) );
	assert_same( 'auto', AssignmentRules::source( AssignmentRules::AUTO, false, false ) );
	assert_same( 'auto', AssignmentRules::source( AssignmentRules::SHARED, false, false ) );
} );

test( 'normalize accepts a known mode and falls back otherwise', function () {
	assert_same( AssignmentRules::CUSTOMER, AssignmentRules::normalize( AssignmentRules::CUSTOMER ) );
	assert_same( AssignmentRules::AUTO, AssignmentRules::normalize( 'nonsense' ) );
	assert_same( AssignmentRules::OWNER, AssignmentRules::normalize( '', AssignmentRules::OWNER ), 'the caller may pick the fallback' );
	assert_same( AssignmentRules::AUTO, AssignmentRules::normalize( null ) );
} );

test( 'modes() lists exactly the four supported modes', function () {
	$modes = AssignmentRules::modes();
	assert_same( 4, count( $modes ) );
	foreach ( array( AssignmentRules::SHARED, AssignmentRules::AUTO, AssignmentRules::CUSTOMER, AssignmentRules::OWNER ) as $m ) {
		assert_true( in_array( $m, $modes, true ), $m );
	}
} );
