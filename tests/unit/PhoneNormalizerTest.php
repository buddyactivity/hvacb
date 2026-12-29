<?php
/**
 * Phone normalization to E.164 and mobile validation.
 *
 * These run against RegionProfile's shipped defaults (dial 91, 10 national
 * digits, trunk 0), which the bootstrap's get_option shim selects by returning
 * the caller's default.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Support\PhoneNormalizer;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Support\PhoneNormalizer' );

test( 'a plain national mobile number gains its country code', function () {
	assert_same( '+919876543210', PhoneNormalizer::normalize( '9876543210' ) );
} );

test( 'the trunk prefix is stripped before the country code is added', function () {
	assert_same( '+919876543210', PhoneNormalizer::normalize( '09876543210' ) );
} );

test( 'a number that already carries its country code is not doubled', function () {
	assert_same( '+919876543210', PhoneNormalizer::normalize( '919876543210' ) );
	assert_same( '+919876543210', PhoneNormalizer::normalize( '+919876543210' ) );
} );

test( 'the international 00 prefix is treated as a plus', function () {
	assert_same( '+919876543210', PhoneNormalizer::normalize( '00919876543210' ) );
} );

test( 'punctuation and spacing are discarded', function () {
	foreach ( array( '98765 43210', '98765-43210', '(98765) 43210', '+91 98765 43210', '98765.43210' ) as $written ) {
		assert_same( '+919876543210', PhoneNormalizer::normalize( $written ), $written );
	}
} );

test( 'a foreign number keeps its own country code', function () {
	assert_same( '+14155552671', PhoneNormalizer::normalize( '+1 415 555 2671' ) );
	assert_same( '+442079460958', PhoneNormalizer::normalize( '+44 20 7946 0958' ) );
} );

test( 'an empty or digitless value normalizes to an empty string', function () {
	foreach ( array( '', '   ', 'not a phone', '---', null ) as $junk ) {
		assert_same( '', PhoneNormalizer::normalize( $junk ), var_export( $junk, true ) );
	}
} );

test( 'normalizing is idempotent, so a stored number is never mangled twice', function () {
	foreach ( array( '9876543210', '09876543210', '+1 415 555 2671' ) as $input ) {
		$once = PhoneNormalizer::normalize( $input );
		assert_same( $once, PhoneNormalizer::normalize( $once ), 'second pass over ' . $once );
	}
} );

test( 'an explicit country code overrides the default', function () {
	assert_same( '+14155552671', PhoneNormalizer::normalize( '4155552671', '1' ) );
} );

test( 'a valid Indian mobile passes validation', function () {
	foreach ( array( '9876543210', '09876543210', '+919876543210', '8123456789', '7012345678', '6012345678' ) as $ok ) {
		assert_true( PhoneNormalizer::is_valid( $ok ), $ok );
	}
} );

test( 'a landline-style number outside the mobile range is refused', function () {
	foreach ( array( '5876543210', '1234567890', '0123456789' ) as $bad ) {
		assert_false( PhoneNormalizer::is_valid( $bad ), $bad . ' is not a mobile number' );
	}
} );

test( 'a number too short for the national format is refused', function () {
	foreach ( array( '12345', '987654321', '1234' ) as $bad ) {
		assert_false( PhoneNormalizer::is_valid( $bad ), $bad );
	}
} );

/**
 * Pins today's behaviour rather than endorsing it. An 11-digit entry is no longer
 * a national number, so it is read as a FOREIGN number whose country code happens
 * to be "987" and it clears the generic E.164 length check. The practical effect is
 * that a mistyped Indian mobile with one extra digit is accepted.
 *
 * Reported in REMAINING_IMPROVEMENTS.md and deliberately NOT changed in 3.13.2:
 * tightening this risks rejecting genuine foreign numbers, which needs its own
 * decision about which country formats to recognise.
 */
test( 'KNOWN EDGE CASE: an over-long national number is read as a foreign one', function () {
	assert_same( '+98765432101', PhoneNormalizer::normalize( '98765432101' ) );
	assert_true( PhoneNormalizer::is_valid( '98765432101' ), 'accepted today as a foreign number, not an Indian mobile' );
} );

test( 'an empty value is not valid', function () {
	assert_false( PhoneNormalizer::is_valid( '' ) );
	assert_false( PhoneNormalizer::is_valid( '   ' ) );
	assert_false( PhoneNormalizer::is_valid( 'abc' ) );
} );

test( 'a foreign number is accepted inside the E.164 length envelope', function () {
	assert_true( PhoneNormalizer::is_valid( '+14155552671' ) );
	assert_false( PhoneNormalizer::is_valid( '+1 41' ), 'too short to dial' );
	assert_false( PhoneNormalizer::is_valid( '+1234567890123456789' ), 'longer than E.164 allows' );
} );
