<?php
/**
 * Which payment methods are offered, which the customer may choose, and when an
 * unpaid hold on a slot may be released.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Payments\PaymentRules;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Payments\PaymentRules' );

/** Owner settings with every manual method switched on. */
function hvacb_pay_settings( array $over = array() ): array {
	return $over + array(
		'upi_enabled'          => 1,
		'upi_id'               => 'shop@okaxis',
		'bank_enabled'         => 1,
		'bank_details'         => 'Account 123456, IFSC ABCD0001234',
		'pay_at_visit_enabled' => 1,
	);
}

function hvacb_pay_ctx( array $over = array() ): array {
	return $over + array(
		'total_minor'      => 150000,
		'is_enquiry'       => 0,
		'native_gateways'  => array( 'offline_payment' => true ),
		'online_ready'     => 0,
	);
}

test( 'nothing to pay returns the none method', function () {
	assert_same( array( PaymentRules::NONE ), PaymentRules::allowed( hvacb_pay_settings(), hvacb_pay_ctx( array( 'total_minor' => 0 ) ) ) );
	assert_same( array( PaymentRules::NONE ), PaymentRules::allowed( hvacb_pay_settings(), hvacb_pay_ctx( array( 'is_enquiry' => 1 ) ) ) );
} );

test( 'a negative total is treated as nothing to pay', function () {
	assert_same( array( PaymentRules::NONE ), PaymentRules::allowed( hvacb_pay_settings(), hvacb_pay_ctx( array( 'total_minor' => -100 ) ) ) );
} );

test( 'without the native offline gateway no method is offered at all', function () {
	$ctx = hvacb_pay_ctx( array( 'native_gateways' => array() ) );
	assert_same( array(), PaymentRules::allowed( hvacb_pay_settings(), $ctx ), 'fails closed rather than offering a method the store cannot record' );
} );

test( 'the enabled manual methods are offered in display order', function () {
	assert_same(
		array( PaymentRules::UPI, PaymentRules::BANK, PaymentRules::AT_VISIT ),
		PaymentRules::allowed( hvacb_pay_settings(), hvacb_pay_ctx() )
	);
} );

test( 'online comes first when a gateway is ready and switched on', function () {
	$out = PaymentRules::allowed( hvacb_pay_settings(), hvacb_pay_ctx( array( 'online_ready' => 1 ) ) );
	assert_same( PaymentRules::ONLINE, $out[0] );
} );

test( 'online is withheld unless the context says it is ready', function () {
	assert_false( in_array( PaymentRules::ONLINE, PaymentRules::allowed( hvacb_pay_settings(), hvacb_pay_ctx() ), true ) );
} );

test( 'UPI needs both the switch and a usable VPA', function () {
	assert_false( in_array( PaymentRules::UPI, PaymentRules::allowed( hvacb_pay_settings( array( 'upi_enabled' => 0 ) ), hvacb_pay_ctx() ), true ) );
	assert_false( in_array( PaymentRules::UPI, PaymentRules::allowed( hvacb_pay_settings( array( 'upi_id' => '' ) ), hvacb_pay_ctx() ), true ), 'switched on with no VPA is not offerable' );
} );

test( 'bank transfer needs both the switch and the account details', function () {
	assert_false( in_array( PaymentRules::BANK, PaymentRules::allowed( hvacb_pay_settings( array( 'bank_enabled' => 0 ) ), hvacb_pay_ctx() ), true ) );
	assert_false( in_array( PaymentRules::BANK, PaymentRules::allowed( hvacb_pay_settings( array( 'bank_details' => '   ' ) ), hvacb_pay_ctx() ), true ), 'whitespace is not account details' );
} );

test( 'every method switched off offers nothing', function () {
	$off = array( 'upi_enabled' => 0, 'bank_enabled' => 0, 'pay_at_visit_enabled' => 0 );
	assert_same( array(), PaymentRules::allowed( hvacb_pay_settings( $off ), hvacb_pay_ctx() ) );
} );

test( 'choose honours a method that is offered', function () {
	assert_same( PaymentRules::BANK, PaymentRules::choose( PaymentRules::BANK, array( PaymentRules::UPI, PaymentRules::BANK ) ) );
} );

test( 'choose refuses a method that is not offered', function () {
	assert_same( '', PaymentRules::choose( PaymentRules::AT_VISIT, array( PaymentRules::UPI ) ), 'a disabled method must not slip through from the request' );
	assert_same( '', PaymentRules::choose( 'bitcoin', array( PaymentRules::UPI ) ) );
} );

test( 'choose takes the only option when the customer sent nothing', function () {
	assert_same( PaymentRules::UPI, PaymentRules::choose( '', array( PaymentRules::UPI ) ) );
	assert_same( '', PaymentRules::choose( '', array( PaymentRules::UPI, PaymentRules::BANK ) ), 'with two options the customer must pick' );
	assert_same( '', PaymentRules::choose( '', array() ) );
} );

test( 'choose short-circuits to none when there is nothing to pay', function () {
	assert_same( PaymentRules::NONE, PaymentRules::choose( PaymentRules::UPI, array( PaymentRules::NONE ) ) );
} );

test( 'only the methods a customer reports by hand count as prepaid', function () {
	assert_true( PaymentRules::is_prepaid( PaymentRules::UPI ) );
	assert_true( PaymentRules::is_prepaid( PaymentRules::BANK ) );
	assert_false( PaymentRules::is_prepaid( PaymentRules::ONLINE ), 'a gateway confirms itself: there is nothing for a customer to claim' );
	assert_false( PaymentRules::is_prepaid( PaymentRules::AT_VISIT ) );
	assert_false( PaymentRules::is_prepaid( PaymentRules::NONE ) );
} );

test( 'the methods that pay before the visit are the ones that hold a slot', function () {
	assert_true( PaymentRules::holds_slot( PaymentRules::UPI ) );
	assert_true( PaymentRules::holds_slot( PaymentRules::BANK ) );
	assert_true( PaymentRules::holds_slot( PaymentRules::ONLINE ) );
	assert_false( PaymentRules::holds_slot( PaymentRules::AT_VISIT ), 'pay at the visit has nothing to wait for' );
} );

test( 'hold_expiry adds the configured minutes in UTC', function () {
	$now = gmmktime( 9, 0, 0, 11, 22, 2026 );
	assert_same( '2026-11-22 09:30:00', PaymentRules::hold_expiry( PaymentRules::UPI, $now, 30 ) );
} );

test( 'hold_expiry is null when nothing should expire', function () {
	$now = gmmktime( 9, 0, 0, 11, 22, 2026 );
	assert_same( null, PaymentRules::hold_expiry( PaymentRules::AT_VISIT, $now, 30 ), 'this method never holds' );
	assert_same( null, PaymentRules::hold_expiry( PaymentRules::UPI, $now, 0 ), 'zero minutes means no automatic release' );
	assert_same( null, PaymentRules::hold_expiry( PaymentRules::UPI, $now, -5 ) );
} );

/** An expired, unpaid, untouched UPI hold: the one case that may be released. */
function hvacb_hold( array $over = array() ): array {
	return $over + array(
		'payment_method'           => PaymentRules::UPI,
		'payment_hold_expires_at'  => '2026-11-22 09:00:00',
		'total_minor'              => 150000,
		'status'                   => 'success',
		'fulfilment_status'        => 'not_started',
		'is_test'                  => 0,
		'paid_minor'               => 0,
		'payment_evidence_status'  => '',
	);
}

test( 'an expired unpaid hold may be released', function () {
	assert_true( PaymentRules::should_release( hvacb_hold(), '2026-11-22 09:00:01' ) );
	assert_true( PaymentRules::should_release( hvacb_hold(), '2026-11-22 09:00:00' ), 'exactly at the deadline' );
} );

test( 'a hold that has not expired is kept', function () {
	assert_false( PaymentRules::should_release( hvacb_hold(), '2026-11-22 08:59:59' ) );
} );

test( 'a method that holds nothing, or a missing deadline, is never released', function () {
	assert_false( PaymentRules::should_release( hvacb_hold( array( 'payment_method' => PaymentRules::AT_VISIT ) ), '2026-11-30 00:00:00' ) );
	assert_false( PaymentRules::should_release( hvacb_hold( array( 'payment_hold_expires_at' => null ) ), '2026-11-30 00:00:00' ) );
} );

test( 'money already received protects the slot', function () {
	assert_false( PaymentRules::should_release( hvacb_hold( array( 'paid_minor' => 1 ) ), '2026-11-30 00:00:00' ), 'one paisa received is still received' );
} );

test( 'a reported or accepted payment protects the slot from expiry', function () {
	foreach ( array( 'reported', 'accepted' ) as $state ) {
		assert_false( PaymentRules::should_release( hvacb_hold( array( 'payment_evidence_status' => $state ) ), '2026-11-30 00:00:00' ), $state );
	}
} );

test( 'a free or trial booking never holds a service slot', function () {
	assert_false( PaymentRules::should_release( hvacb_hold( array( 'total_minor' => 0 ) ), '2026-11-30 00:00:00' ) );
} );

test( 'work already started, a cancelled booking or a test booking is never released', function () {
	assert_false( PaymentRules::should_release( hvacb_hold( array( 'fulfilment_status' => 'in_progress' ) ), '2026-11-30 00:00:00' ) );
	assert_false( PaymentRules::should_release( hvacb_hold( array( 'status' => 'cancelled' ) ), '2026-11-30 00:00:00' ) );
	assert_false( PaymentRules::should_release( hvacb_hold( array( 'is_test' => 1 ) ), '2026-11-30 00:00:00' ) );
} );

test( 'the order note label names the method without implying money was taken', function () {
	assert_same( '', PaymentRules::order_note_label( 'nonsense' ) );
	foreach ( array( PaymentRules::UPI, PaymentRules::BANK, PaymentRules::AT_VISIT, PaymentRules::ONLINE ) as $m ) {
		assert_true( '' !== PaymentRules::order_note_label( $m ), $m . ' has a label' );
	}
} );
