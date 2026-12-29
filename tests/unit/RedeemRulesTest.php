<?php
/**
 * Plan redemption limits: how many units a booking may spend, the day-and-time
 * windows a plan may be used in, and the "N uses in any D days" cap.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Plans\RedeemRules;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Plans\RedeemRules' );

test( 'allowed_units spends the whole balance when nothing is limited', function () {
	$r = RedeemRules::sanitize( array( 'basis' => 'item' ) );
	assert_same( 5, RedeemRules::allowed_units( $r, 5 ) );
	assert_same( 0, RedeemRules::allowed_units( $r, 0 ) );
} );

test( 'allowed_units never returns more than the balance, or a negative', function () {
	$r = RedeemRules::sanitize( array( 'basis' => 'item' ) );
	assert_same( 0, RedeemRules::allowed_units( $r, -3 ), 'a negative balance is not credit' );
	assert_same( 2, RedeemRules::allowed_units( $r, 2, 99 ), 'asking for more than the balance cannot invent units' );
} );

test( 'allowed_units respects the plan per-booking cap', function () {
	$r = RedeemRules::sanitize( array( 'basis' => 'item', 'max_units' => 2 ) );
	assert_same( 2, RedeemRules::allowed_units( $r, 10 ) );
} );

test( 'allowed_units honours a customer asking for fewer than allowed', function () {
	$r = RedeemRules::sanitize( array( 'basis' => 'item', 'max_units' => 5 ) );
	assert_same( 1, RedeemRules::allowed_units( $r, 10, 1 ) );
	assert_same( 5, RedeemRules::allowed_units( $r, 10, 0 ), 'zero means as many as allowed' );
} );

test( 'the booking basis always spends exactly one unit', function () {
	$r = RedeemRules::sanitize( array( 'basis' => 'booking', 'max_units' => 9 ) );
	assert_same( 1, RedeemRules::allowed_units( $r, 10 ) );
	assert_same( 1, RedeemRules::allowed_units( $r, 10, 7 ), 'the customer cannot spend more on a whole-booking plan' );
	assert_same( 0, RedeemRules::allowed_units( $r, 0 ) );
} );

test( 'sanitize clears a per-booking cap on the booking basis', function () {
	$r = RedeemRules::sanitize( array( 'basis' => 'booking', 'max_units' => 9 ) );
	assert_same( 0, $r['max_units'], 'a cap is meaningless when one unit covers the booking' );
} );

test( 'sanitize falls back to the default basis for an unknown value', function () {
	assert_same( 'item', RedeemRules::sanitize( array( 'basis' => 'everything' ) )['basis'] );
	assert_same( 'item', RedeemRules::sanitize( 'not an array' )['basis'] );
	assert_same( 'item', RedeemRules::sanitize( array() )['basis'] );
} );

test( 'sanitize clamps the period limits into range', function () {
	$r = RedeemRules::sanitize( array( 'period_uses' => 9999, 'period_days' => 9999 ) );
	assert_same( 999, $r['period_uses'] );
	assert_same( 365, $r['period_days'] );
	$low = RedeemRules::sanitize( array( 'period_uses' => -5, 'period_days' => 0 ) );
	assert_same( 0, $low['period_uses'] );
	assert_same( 1, $low['period_days'], 'a period is at least one day' );
} );

test( 'sanitize drops windows with no valid weekday', function () {
	$r = RedeemRules::sanitize( array( 'windows' => array( array( 'days' => array( 0, 8, 99 ), 'from' => '09:00', 'to' => '17:00' ) ) ) );
	assert_same( array(), $r['windows'] );
} );

test( 'sanitize keeps at most four windows', function () {
	$many = array();
	for ( $i = 0; $i < 9; $i++ ) {
		$many[] = array( 'days' => array( 1 ), 'from' => '09:00', 'to' => '10:00' );
	}
	assert_same( 4, count( RedeemRules::sanitize( array( 'windows' => $many ) )['windows'] ) );
} );

test( 'sanitize repairs a bad time and a window that would run past midnight', function () {
	$r = RedeemRules::sanitize( array( 'windows' => array( array( 'days' => array( 1 ), 'from' => '25:00', 'to' => 'nonsense' ) ) ) );
	assert_same( '00:00', $r['windows'][0]['from'] );
	assert_same( '23:59', $r['windows'][0]['to'] );

	$wrap = RedeemRules::sanitize( array( 'windows' => array( array( 'days' => array( 1 ), 'from' => '18:00', 'to' => '02:00' ) ) ) );
	assert_same( '23:59', $wrap['windows'][0]['to'], 'a window ends at the end of its own day' );
} );

test( 'sanitize discards windows when the owner chose "any time"', function () {
	$in = array( 'when' => 'any', 'windows' => array( array( 'days' => array( 1 ), 'from' => '09:00', 'to' => '17:00' ) ) );
	assert_same( array(), RedeemRules::sanitize( $in )['windows'], 'leftover form rows must not re-impose a limit' );
} );

test( 'sanitize sorts and de-duplicates the days of a window', function () {
	$r = RedeemRules::sanitize( array( 'windows' => array( array( 'days' => array( 5, 1, 3, 1 ), 'from' => '09:00', 'to' => '17:00' ) ) ) );
	assert_same( array( 1, 3, 5 ), $r['windows'][0]['days'] );
} );

test( 'weekday returns the ISO day, Monday being 1', function () {
	assert_same( 1, RedeemRules::weekday( '2026-11-23' ) );
	assert_same( 7, RedeemRules::weekday( '2026-11-22' ) );
	assert_same( 0, RedeemRules::weekday( 'not-a-date' ), 'an unparseable date is no weekday at all' );
} );

test( 'no window means a plan may be used at any time', function () {
	$r = RedeemRules::sanitize( array() );
	assert_true( RedeemRules::in_window( $r, '2026-11-22', '03:00' ) );
} );

test( 'in_window accepts a time inside the window, boundaries included', function () {
	$r = RedeemRules::sanitize( array( 'windows' => array( array( 'days' => array( 1 ), 'from' => '09:00', 'to' => '17:00' ) ) ) );
	assert_true( RedeemRules::in_window( $r, '2026-11-23', '09:00' ), 'opening minute' );
	assert_true( RedeemRules::in_window( $r, '2026-11-23', '17:00' ), 'closing minute' );
	assert_true( RedeemRules::in_window( $r, '2026-11-23', '13:30' ) );
} );

test( 'in_window refuses a time outside the window or a day not listed', function () {
	$r = RedeemRules::sanitize( array( 'windows' => array( array( 'days' => array( 1 ), 'from' => '09:00', 'to' => '17:00' ) ) ) );
	assert_false( RedeemRules::in_window( $r, '2026-11-23', '08:59' ) );
	assert_false( RedeemRules::in_window( $r, '2026-11-23', '17:01' ) );
	assert_false( RedeemRules::in_window( $r, '2026-11-24', '13:00' ), 'Tuesday is not in the window' );
} );

test( 'in_window accepts a match in any one of several windows', function () {
	$r = RedeemRules::sanitize( array( 'windows' => array(
		array( 'days' => array( 1 ), 'from' => '09:00', 'to' => '12:00' ),
		array( 'days' => array( 6, 7 ), 'from' => '10:00', 'to' => '14:00' ),
	) ) );
	assert_true( RedeemRules::in_window( $r, '2026-11-23', '10:00' ), 'weekday window' );
	assert_true( RedeemRules::in_window( $r, '2026-11-22', '13:00' ), 'weekend window' );
	assert_false( RedeemRules::in_window( $r, '2026-11-22', '09:00' ), 'the weekend window opens later' );
} );

test( 'in_window ignores seconds on the supplied time', function () {
	$r = RedeemRules::sanitize( array( 'windows' => array( array( 'days' => array( 1 ), 'from' => '09:00', 'to' => '17:00' ) ) ) );
	assert_true( RedeemRules::in_window( $r, '2026-11-23', '09:30:45' ) );
} );

test( 'no period limit always passes', function () {
	$r = RedeemRules::sanitize( array( 'period_uses' => 0 ) );
	assert_true( RedeemRules::period_ok( $r, '2026-11-22', array( '2026-11-21', '2026-11-20' ) ) );
} );

test( 'period_ok allows a use while under the cap', function () {
	$r = RedeemRules::sanitize( array( 'period_uses' => 2, 'period_days' => 7 ) );
	assert_true( RedeemRules::period_ok( $r, '2026-11-22', array( '2026-11-20' ) ), 'this would be the second of two' );
} );

test( 'period_ok refuses the use that would exceed the cap', function () {
	$r = RedeemRules::sanitize( array( 'period_uses' => 2, 'period_days' => 7 ) );
	assert_false( RedeemRules::period_ok( $r, '2026-11-22', array( '2026-11-20', '2026-11-21' ) ), 'this would be the third in seven days' );
} );

test( 'period_ok ignores uses that fall outside every window containing the new date', function () {
	$r = RedeemRules::sanitize( array( 'period_uses' => 1, 'period_days' => 7 ) );
	assert_true( RedeemRules::period_ok( $r, '2026-11-22', array( '2026-11-01' ) ), 'three weeks ago does not count' );
	assert_false( RedeemRules::period_ok( $r, '2026-11-22', array( '2026-11-18' ) ), 'four days ago does' );
} );

test( 'period_ok counts a second use on the same day', function () {
	$r = RedeemRules::sanitize( array( 'period_uses' => 1, 'period_days' => 1 ) );
	assert_false( RedeemRules::period_ok( $r, '2026-11-22', array( '2026-11-22' ) ) );
	assert_true( RedeemRules::period_ok( $r, '2026-11-22', array( '2026-11-21' ) ), 'a one-day period resets each day' );
} );

test( 'period_ok ignores unusable entries in the history', function () {
	$r = RedeemRules::sanitize( array( 'period_uses' => 1, 'period_days' => 7 ) );
	assert_true( RedeemRules::period_ok( $r, '2026-11-22', array( null, 123, array(), '' ) ) );
} );

test( 'presets put job trades on the booking basis and others on the item basis', function () {
	foreach ( array( 'hvac', 'plumber', 'electrician', 'packers-movers' ) as $industry ) {
		assert_same( 'booking', RedeemRules::preset( $industry )['basis'], $industry );
	}
	foreach ( array( 'salon', 'restaurant', 'hotel', 'generic' ) as $industry ) {
		assert_same( 'item', RedeemRules::preset( $industry )['basis'], $industry );
	}
} );
