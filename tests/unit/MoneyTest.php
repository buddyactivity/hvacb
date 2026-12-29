<?php
/**
 * Monetary conversion: integer minor units, no float drift, and refusal of
 * anything that is not a plain decimal amount.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Commerce\Money;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_throws;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Commerce\Money' );

test( 'to_minor converts plain two-decimal amounts', function () {
	assert_same( 0, Money::to_minor( '0' ) );
	assert_same( 1, Money::to_minor( '0.01' ) );
	assert_same( 100, Money::to_minor( '1' ) );
	assert_same( 100, Money::to_minor( '1.00' ) );
	assert_same( 1999, Money::to_minor( '19.99' ) );
	assert_same( 123456789, Money::to_minor( '1234567.89' ) );
} );

test( 'to_minor accepts a short fraction and pads it', function () {
	assert_same( 150, Money::to_minor( '1.5' ), '1.5 is 150 minor, not 15' );
	assert_same( 1050, Money::to_minor( '10.5' ) );
} );

test( 'to_minor strips trailing zeros before counting decimals', function () {
	assert_same( 100, Money::to_minor( '1.000000' ), 'trailing zeros are not excess precision' );
} );

test( 'to_minor refuses more precision than the currency has', function () {
	assert_throws( InvalidArgumentException::class, static function () { Money::to_minor( '1.005' ); } );
	assert_throws( InvalidArgumentException::class, static function () { Money::to_minor( '0.001' ) ; } );
} );

test( 'to_minor refuses anything that is not a plain decimal number', function () {
	foreach ( array( '', 'abc', '1,000.00', '1 000', 'Rs 100', '1e3', '--1', '1.2.3', '+1' ) as $bad ) {
		assert_throws( InvalidArgumentException::class, static function () use ( $bad ) { Money::to_minor( $bad ); }, 'rejects ' . var_export( $bad, true ) );
	}
} );

test( 'to_minor keeps the sign of a negative amount, as a refund needs', function () {
	assert_same( -1999, Money::to_minor( '-19.99' ) );
	assert_same( -1, Money::to_minor( '-0.01' ) );
} );

test( 'to_minor honours a zero-decimal currency', function () {
	assert_same( 500, Money::to_minor( '500', 0 ) );
	assert_throws( InvalidArgumentException::class, static function () { Money::to_minor( '500.50', 0 ); }, 'JPY has no paise' );
} );

test( 'to_minor handles a float without binary drift', function () {
	assert_same( 1999, Money::to_minor( 19.99 ), '19.99 as a float must not land on 1998' );
	assert_same( 1, Money::to_minor( 0.01 ) );
	assert_same( 7000, Money::to_minor( 70.0 ) );
} );

test( 'to_decimal renders minor units back to a padded decimal string', function () {
	assert_same( '0.00', Money::to_decimal( 0 ) );
	assert_same( '0.01', Money::to_decimal( 1 ) );
	assert_same( '0.99', Money::to_decimal( 99 ) );
	assert_same( '1.00', Money::to_decimal( 100 ) );
	assert_same( '19.99', Money::to_decimal( 1999 ) );
	assert_same( '-19.99', Money::to_decimal( -1999 ) );
} );

test( 'to_decimal honours a zero-decimal currency', function () {
	assert_same( '500', Money::to_decimal( 500, 0 ) );
} );

test( 'a value survives a round trip in both directions', function () {
	foreach ( array( '0.00', '0.01', '0.99', '1.00', '19.99', '1234567.89', '-19.99' ) as $amount ) {
		assert_same( $amount, Money::to_decimal( Money::to_minor( $amount ) ), 'round trip ' . $amount );
	}
	foreach ( array( 0, 1, 99, 100, 1999, -1999, 123456789 ) as $minor ) {
		assert_same( $minor, Money::to_minor( Money::to_decimal( $minor ) ), 'round trip ' . $minor );
	}
} );
