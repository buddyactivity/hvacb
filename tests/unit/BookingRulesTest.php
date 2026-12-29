<?php
/**
 * Booking submission validation: the gate that stands between a posted form and
 * a booking row. Returns null to accept, or array(code, message) to refuse.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Booking\BookingRules;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Booking\BookingRules' );

/** A valid online immediate booking at the business premises. */
function hvacb_submission( array $over = array() ): array {
	return $over + array(
		'customer_name'  => 'Asha Rao',
		'customer_email' => 'asha@example.com',
		'customer_phone' => '9876543210',
		'booking_mode'   => 'immediate',
		'items'          => array( array( 'product_id' => 101, 'quantity' => 1 ) ),
	);
}

function hvacb_cfg( array $over = array() ): array {
	return $over + array( 'locations' => array( 'business', 'customer' ) );
}

/** The error code only, or null when accepted. */
function hvacb_code( ?array $result ): ?string {
	return null === $result ? null : $result[0];
}

test( 'a complete online submission is accepted', function () {
	assert_same( null, BookingRules::validate( hvacb_submission(), hvacb_cfg() ) );
} );

test( 'the customer name is required', function () {
	assert_same( 'missing_field', hvacb_code( BookingRules::validate( hvacb_submission( array( 'customer_name' => '  ' ) ), hvacb_cfg() ) ) );
} );

test( 'a name of digits or symbols is refused', function () {
	foreach ( array( '12345', '!!!', '<script>', '9 Rao' ) as $bad ) {
		assert_same( 'invalid_name', hvacb_code( BookingRules::validate( hvacb_submission( array( 'customer_name' => $bad ) ), hvacb_cfg() ) ), $bad );
	}
} );

test( 'names with accents, apostrophes and hyphens are accepted', function () {
	foreach ( array( "O'Brien", 'Jean-Luc', 'Ramírez', 'Devi Rao' ) as $ok ) {
		assert_same( null, BookingRules::validate( hvacb_submission( array( 'customer_name' => $ok ) ), hvacb_cfg() ), $ok );
	}
} );

test( 'an online booking requires an email address', function () {
	assert_same( 'missing_field', hvacb_code( BookingRules::validate( hvacb_submission( array( 'customer_email' => '' ) ), hvacb_cfg() ) ) );
} );

test( 'a walk-in may give an email OR a phone number', function () {
	$no_email = hvacb_submission( array( '_staff_entry' => 1, 'customer_email' => '' ) );
	assert_same( null, BookingRules::validate( $no_email, hvacb_cfg() ), 'phone alone is enough at the counter' );

	$neither = hvacb_submission( array( '_staff_entry' => 1, 'customer_email' => '', 'customer_phone' => '' ) );
	assert_same( 'missing_contact', hvacb_code( BookingRules::validate( $neither, hvacb_cfg() ) ) );
} );

test( 'a malformed email is refused', function () {
	foreach ( array( 'not-an-email', 'a@', '@b.com', 'a b@c.com' ) as $bad ) {
		assert_same( 'invalid_email', hvacb_code( BookingRules::validate( hvacb_submission( array( 'customer_email' => $bad ) ), hvacb_cfg() ) ), $bad );
	}
} );

test( 'the walk-in sentinel email is accepted even though it is not deliverable', function () {
	$s = hvacb_submission( array( '_staff_entry' => 1, 'customer_email' => 'asha@no-email.invalid' ) );
	assert_same( null, BookingRules::validate( $s, hvacb_cfg() ) );
	assert_true( BookingRules::is_sentinel( 'asha@no-email.invalid' ) );
	assert_true( BookingRules::is_sentinel( 'ASHA@NO-EMAIL.INVALID' ), 'case must not matter' );
	assert_false( BookingRules::is_sentinel( 'asha@example.com' ) );
	assert_false( BookingRules::is_sentinel( '' ) );
} );

test( 'an invalid phone number is refused, and the alternate one too', function () {
	assert_same( 'invalid_phone', hvacb_code( BookingRules::validate( hvacb_submission( array( 'customer_phone' => 'abc' ) ), hvacb_cfg() ) ) );
	assert_same( 'invalid_alt_phone', hvacb_code( BookingRules::validate( hvacb_submission( array( 'customer_alt_phone' => 'xyz' ) ), hvacb_cfg() ) ) );
} );

test( 'the caller may supply its own phone validator', function () {
	$cfg = hvacb_cfg( array( 'phone_valid' => static function ( $p ) { return '9876543210' === $p; } ) );
	assert_same( null, BookingRules::validate( hvacb_submission(), $cfg ) );
	assert_same( 'invalid_phone', hvacb_code( BookingRules::validate( hvacb_submission( array( 'customer_phone' => '9000000000' ) ), $cfg ) ) );
} );

test( 'the booking mode must be one of the two supported values', function () {
	foreach ( array( '', 'later', 'URGENT', null ) as $bad ) {
		assert_same( 'invalid_booking_mode', hvacb_code( BookingRules::validate( hvacb_submission( array( 'booking_mode' => $bad ) ), hvacb_cfg() ) ), var_export( $bad, true ) );
	}
} );

test( 'an empty cart is refused', function () {
	foreach ( array( array(), null, 'nope' ) as $bad ) {
		assert_same( 'empty_cart', hvacb_code( BookingRules::validate( hvacb_submission( array( 'items' => $bad ) ), hvacb_cfg() ) ), var_export( $bad, true ) );
	}
} );

test( 'an oversized cart is refused at the configured limit', function () {
	$many = array_fill( 0, 25, array( 'product_id' => 101, 'quantity' => 1 ) );
	assert_same( 'too_many_items', hvacb_code( BookingRules::validate( hvacb_submission( array( 'items' => $many ) ), hvacb_cfg() ) ) );
	assert_same( null, BookingRules::validate( hvacb_submission( array( 'items' => $many ) ), hvacb_cfg( array( 'max_items' => 30 ) ) ), 'the limit is configurable' );
} );

test( 'a scheduled booking needs a date and a time', function () {
	$s = hvacb_submission( array( 'booking_mode' => 'scheduled' ) );
	assert_same( 'missing_schedule', hvacb_code( BookingRules::validate( $s, hvacb_cfg() ) ) );

	$ok = hvacb_submission( array( 'booking_mode' => 'scheduled', 'appointment_date' => '2026-12-01', 'appointment_start_time' => '10:30' ) );
	assert_same( null, BookingRules::validate( $ok, hvacb_cfg() ) );
} );

test( 'a scheduled booking may require a named team member', function () {
	$s = hvacb_submission( array( 'booking_mode' => 'scheduled', 'appointment_date' => '2026-12-01', 'appointment_start_time' => '10:30' ) );
	assert_same( 'missing_schedule', hvacb_code( BookingRules::validate( $s, hvacb_cfg( array( 'require_staff' => true ) ) ) ) );
	$s['staff_id'] = 5;
	assert_same( null, BookingRules::validate( $s, hvacb_cfg( array( 'require_staff' => true ) ) ) );
} );

test( 'an impossible appointment date or time is refused', function () {
	$base = array( 'booking_mode' => 'scheduled', 'appointment_start_time' => '10:30' );
	foreach ( array( '2026-02-30', '01-12-2026', '2026-13-01' ) as $bad ) {
		$s = hvacb_submission( $base + array( 'appointment_date' => $bad ) );
		assert_same( 'invalid_date', hvacb_code( BookingRules::validate( $s, hvacb_cfg() ) ), $bad );
	}
	foreach ( array( '25:00', '10:60', '9:30', 'morning' ) as $bad ) {
		$s = hvacb_submission( array( 'booking_mode' => 'scheduled', 'appointment_date' => '2026-12-01', 'appointment_start_time' => $bad ) );
		assert_same( 'invalid_time', hvacb_code( BookingRules::validate( $s, hvacb_cfg() ) ), $bad );
	}
} );

test( 'a service location the business does not offer is refused', function () {
	$s = hvacb_submission( array( 'service_location' => 'customer' ) );
	assert_same( 'invalid_service_location', hvacb_code( BookingRules::validate( $s, hvacb_cfg( array( 'locations' => array( 'business' ) ) ) ) ) );
	assert_same( 'invalid_service_location', hvacb_code( BookingRules::validate( hvacb_submission( array( 'service_location' => 'moon' ) ), hvacb_cfg() ) ) );
} );

test( 'an at-home visit needs a street, a city and a country', function () {
	$at_home = static function ( array $address ) {
		return hvacb_submission( array( 'service_location' => 'customer', 'service_address' => $address ) );
	};
	assert_same( 'missing_service_address', hvacb_code( BookingRules::validate( $at_home( array() ), hvacb_cfg() ) ) );
	assert_same( 'missing_service_address', hvacb_code( BookingRules::validate( $at_home( array( 'address_line1' => '12 Main St' ) ), hvacb_cfg() ) ), 'city is required too' );
	assert_same( 'missing_service_country', hvacb_code( BookingRules::validate( $at_home( array( 'address_line1' => '12 Main St', 'city' => 'Pune' ) ), hvacb_cfg() ) ) );
} );

test( 'an Indian service address needs a valid PIN code and a state', function () {
	$addr = array( 'address_line1' => '12 Main St', 'city' => 'Pune', 'country' => 'IN' );
	$at_home = static function ( array $extra ) use ( $addr ) {
		return hvacb_submission( array( 'service_location' => 'customer', 'service_address' => $extra + $addr ) );
	};
	assert_same( 'missing_service_postcode', hvacb_code( BookingRules::validate( $at_home( array() ), hvacb_cfg() ) ) );
	assert_same( 'invalid_service_postcode', hvacb_code( BookingRules::validate( $at_home( array( 'postal_code' => '12345' ) ), hvacb_cfg() ) ), 'five digits is not a PIN' );
	assert_same( 'invalid_service_postcode', hvacb_code( BookingRules::validate( $at_home( array( 'postal_code' => '011001' ) ), hvacb_cfg() ) ), 'a PIN cannot start with zero' );
	assert_same( 'missing_service_state', hvacb_code( BookingRules::validate( $at_home( array( 'postal_code' => '411001' ) ), hvacb_cfg() ) ) );
	assert_same( null, BookingRules::validate( $at_home( array( 'postal_code' => '411001', 'state' => 'Maharashtra' ) ), hvacb_cfg() ) );
} );

test( 'a billing address, once started, must be complete', function () {
	$with = static function ( array $billing ) {
		return hvacb_submission( array( 'billing_address' => $billing ) );
	};
	assert_same( 'invalid_billing_address', hvacb_code( BookingRules::validate( $with( array( 'address_line1' => '9 Hill Rd' ) ), hvacb_cfg() ) ) );
	assert_same( 'missing_billing_location', hvacb_code( BookingRules::validate( $with( array( 'address_line1' => '9 Hill Rd', 'city' => 'Pune', 'country' => 'IN' ) ), hvacb_cfg() ) ) );
	assert_same( 'invalid_billing_postcode', hvacb_code( BookingRules::validate( $with( array( 'address_line1' => '9 Hill Rd', 'city' => 'Pune', 'country' => 'IN', 'state' => 'MH', 'postal_code' => '99' ) ), hvacb_cfg() ) ) );
	assert_same( null, BookingRules::validate( $with( array( 'address_line1' => '9 Hill Rd', 'city' => 'Pune', 'country' => 'IN', 'state' => 'MH', 'postal_code' => '411001' ) ), hvacb_cfg() ) );
} );

test( 'an absent billing address is fine', function () {
	assert_same( null, BookingRules::validate( hvacb_submission( array( 'billing_address' => array() ) ), hvacb_cfg() ) );
} );

test( 'billing-basis tax demands an address rather than quoting zero tax', function () {
	$cfg = hvacb_cfg( array( 'tax_enabled' => true, 'tax_basis' => 'billing' ) );
	assert_same( 'billing_address_required', hvacb_code( BookingRules::validate( hvacb_submission(), $cfg ) ) );
} );

test( 'billing-basis tax is satisfied when the visit address doubles as billing', function () {
	$cfg = hvacb_cfg( array( 'tax_enabled' => true, 'tax_basis' => 'billing' ) );
	$s   = hvacb_submission( array(
		'service_location'        => 'customer',
		'billing_same_as_service' => 1,
		'service_address'         => array( 'address_line1' => '12 Main St', 'city' => 'Pune', 'country' => 'IN', 'postal_code' => '411001', 'state' => 'MH' ),
	) );
	assert_same( null, BookingRules::validate( $s, $cfg ) );
} );

test( 'shipping-basis tax demands an address for a visit at the premises', function () {
	$cfg = hvacb_cfg( array( 'tax_enabled' => true, 'tax_basis' => 'shipping' ) );
	assert_same( 'tax_address_required', hvacb_code( BookingRules::validate( hvacb_submission(), $cfg ) ) );
} );

test( 'store-basis tax needs no customer address', function () {
	$cfg = hvacb_cfg( array( 'tax_enabled' => true, 'tax_basis' => 'store' ) );
	assert_same( null, BookingRules::validate( hvacb_submission(), $cfg ) );
} );
