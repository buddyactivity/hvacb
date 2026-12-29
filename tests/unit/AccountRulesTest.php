<?php
defined( 'HVACB_TESTING' ) || exit;

use HVACB\Account\AccountRules;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Account\AccountRules' );

function hvacb_acc_row( array $o = array() ) {
	return array_merge( array( 'status' => 'confirmed', 'confirmation_status' => 'confirmed', 'fulfilment_status' => 'not_started', 'appointment_date' => '2026-12-10', 'appointment_start_time' => '10:00:00', 'total_minor' => 1000, 'paid_minor' => 0, 'payment_state' => 'unpaid' ), $o );
}

test( 'rows that never became a booking are hidden', function () {
	assert_same( false, AccountRules::visible( hvacb_acc_row( array( 'status' => 'failed' ) ) ) );
	assert_same( false, AccountRules::visible( hvacb_acc_row( array( 'is_test' => 1 ) ) ) );
	assert_same( true, AccountRules::visible( hvacb_acc_row() ) );
} );

test( 'upcoming and past are split and sorted', function () {
	$s = AccountRules::split( array(
		hvacb_acc_row( array( 'appointment_date' => '2026-12-20' ) ),
		hvacb_acc_row( array( 'appointment_date' => '2026-12-08' ) ),
		hvacb_acc_row( array( 'appointment_date' => '2026-11-01' ) ),
		hvacb_acc_row( array( 'status' => 'cancelled' ) ),
		hvacb_acc_row( array( 'fulfilment_status' => 'completed', 'appointment_date' => '2026-12-01' ) ),
	), '2026-12-05' );
	assert_same( '2026-12-08', $s['upcoming'][0]['row']['appointment_date'] );
	assert_same( 2, count( $s['upcoming'] ) );
	assert_same( array( 'cancelled', 'completed', 'awaiting_update' ), array_column( $s['past'], 'status' ) );
} );

test( 'nothing is asked for on cancelled, paid or unpriced bookings', function () {
	assert_same( 1000, AccountRules::due( hvacb_acc_row() ) );
	assert_same( 0, AccountRules::due( hvacb_acc_row( array( 'status' => 'cancelled' ) ) ) );
	assert_same( 0, AccountRules::due( hvacb_acc_row( array( 'is_enquiry' => 1 ) ) ) );
	assert_same( 0, AccountRules::due( hvacb_acc_row( array( 'payment_state' => 'part_refunded' ) ) ) );
} );

test( 'only the exact proved email opens an account', function () {
	assert_same( true, AccountRules::proved( 'a@example.com', 'A@example.com' ) );
	assert_same( false, AccountRules::proved( '', 'a@example.com' ) );
	assert_same( false, AccountRules::proved( 'b@example.com', 'a@example.com' ) );
	assert_same( false, AccountRules::proved( '', '' ) );
} );
