<?php
defined( 'HVACB_TESTING' ) || exit;

use HVACB\Profiles\ProfileRules;
use HVACB\Profiles\ProfileTypes;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Profiles\ProfileRules' );

test( 'a plan kept to one unit', function () {
	$c = static function ( $id, $new = false ) { return array( 'id' => $id, 'new' => $new ); };
	assert_same( '', ProfileRules::plan_unit( 0, array( $c( 0 ) ), array() ) );
	assert_same( 'choose', ProfileRules::plan_unit( 0, array( $c( 0 ) ), array( 1, 2 ) ) );
	assert_same( '', ProfileRules::plan_unit( 1, array( $c( 1 ) ), array( 1, 2 ) ) );
	assert_same( '', ProfileRules::plan_unit( 1, array( $c( 0 ) ), array( 1 ) ) );
	assert_same( 'other_unit', ProfileRules::plan_unit( 1, array( $c( 2 ) ), array( 1, 2 ) ) );
	assert_same( 'other_unit', ProfileRules::plan_unit( 1, array( $c( 0, true ) ), array( 1 ) ) );
	assert_same( 'one_unit', ProfileRules::plan_unit( 1, array( $c( 1 ), $c( 2 ) ), array( 1, 2 ) ) );
} );

test( 'dates are checked and found when near', function () {
	$t = ProfileTypes::for_industry( 'automotive' );
	assert_same( array(), ProfileRules::clean( $t, array( 'insurance_expiry' => '2027-02-30' ) ) );
	$v = array( 'insurance_expiry' => array( 'v' => '2026-12-19' ), 'emission_expiry' => array( 'v' => '2027-03-01' ) );
	assert_same( array( 'insurance_expiry' => '2026-12-19' ), ProfileRules::coming( $t, $v, '2026-12-05', 14 ) );
	assert_same( array(), ProfileRules::coming( $t, $v, '2026-12-20', 14 ) );
} );

test( 'a warranty needs cover text and a date that has not passed', function () {
	assert_same( array( 'warranty_note' => 'Compressor', 'warranty_until' => '2027-03-01' ), ProfileRules::warranty( ' Compressor ', '2027-03-01', '2026-12-05' ) );
	assert_same( array( 'warranty_note' => '', 'warranty_until' => null ), ProfileRules::warranty( 'x', '', '2026-12-05' ) );
	assert_same( null, ProfileRules::warranty( 'Compressor', '2026-12-04', '2026-12-05' ) );
	assert_same( null, ProfileRules::warranty( 'Compressor', '2027-02-30', '2026-12-05' ) );
	assert_same( null, ProfileRules::warranty( '  ', '2027-03-01', '2026-12-05' ) );
} );

test( 'only supported industries have profiles', function () {
	assert_same( 'ac', ProfileTypes::for_industry( 'hvac' )['key'] );
	assert_same( 'vehicle', ProfileTypes::for_industry( 'automotive' )['key'] );
	assert_same( 'pet', ProfileTypes::for_industry( 'pet-services' )['key'] );
	assert_same( null, ProfileTypes::for_industry( 'cafe' ) );
	assert_same( null, ProfileTypes::for_industry( 'packers-movers' ) );
} );

test( 'unknown fields and values are dropped', function () {
	$t = ProfileTypes::for_industry( 'hvac' );
	assert_same( array( 'brand' => 'Acme' ), ProfileRules::clean( $t, array( 'brand' => ' Acme ', 'ac_type' => 'rocket', 'gas_pressure' => '1', 'model' => '' ) ) );
} );

test( 'staff checked values are not overwritten', function () {
	$v = ProfileRules::merge( array(), array( 'capacity' => '1.5 ton' ), 'staff' );
	$v = ProfileRules::merge( $v, array( 'capacity' => '1 ton' ), 'customer' );
	assert_same( '1.5 ton', $v['capacity']['v'] );
	$v = ProfileRules::merge( array( 'brand' => array( 'v' => 'A', 'by' => 'customer' ) ), array( 'brand' => 'B' ), 'service' );
	assert_same( 'A', $v['brand']['v'] );
} );

test( 'a window AC is never offered for a split service', function () {
	$t = ProfileTypes::for_industry( 'hvac' );
	assert_same( false, ProfileRules::compatible( $t, array( 'ac_type' => 'window' ), array( 'ac_type' => 'split' ) ) );
	assert_same( true, ProfileRules::compatible( $t, array( 'ac_type' => 'split', 'capacity' => '1 ton' ), array( 'ac_type' => 'split', 'capacity' => '2 ton' ) ) );
} );

test( 'where a completed unit goes', function () {
	assert_same( array( 'create', 0 ), ProfileRules::target( 0, false, array(), 0 ) );
	assert_same( array( 'link', 4 ), ProfileRules::target( 0, false, array( 4 ), 1 ) );
	assert_same( array( 'create', 0 ), ProfileRules::target( 0, true, array( 4 ), 1 ) );
	assert_same( array( 'none', 0 ), ProfileRules::target( 0, false, array( 4, 5 ), 2 ) );
	assert_same( array( 'link', 5 ), ProfileRules::target( 5, false, array(), 2 ) );
	assert_same( array( 'create', 0 ), ProfileRules::target( 0, false, array(), 1 ) );
} );

test( 'work on one AC does not silence another', function () {
	assert_same( false, ProfileRules::suppresses( array( 1 ), array( 2 ), 2 ) );
	assert_same( true, ProfileRules::suppresses( array( 1 ), array( 1 ), 2 ) );
	assert_same( false, ProfileRules::suppresses( array( 1 ), array(), 2 ) );
	assert_same( false, ProfileRules::suppresses( array( 1 ), array( -1 ), 1 ) );
	assert_same( true, ProfileRules::suppresses( array( 1 ), array( 0 ), 1 ) );
	assert_same( false, ProfileRules::suppresses( array( 1, 2 ), array( 1 ), 2 ) );
	assert_same( true, ProfileRules::suppresses( array(), array(), 0 ) );
} );

test( 'names fall back to the summary', function () {
	$t = ProfileTypes::for_industry( 'hvac' );
	assert_same( 'Split · 1.5 ton', ProfileRules::name( $t, '', array( 'ac_type' => 'split', 'capacity' => '1.5 ton' ) ) );
	assert_same( 'Bedroom', ProfileRules::name( $t, 'Bedroom', array() ) );
	assert_same( 'AC', ProfileRules::name( $t, '', array() ) );
} );

test( 'only names the customer would not already know go into messages', function () {
	$t       = ProfileTypes::for_industry( 'hvac' );
	$service = array( 'ac_type' => array( 'v' => 'split', 'by' => 'service' ), 'capacity' => array( 'v' => '1.5 ton', 'by' => 'service' ) );
	assert_same( '', ProfileRules::short_label( $t, '', $service ) );
	assert_same( 'Bedroom', ProfileRules::short_label( $t, ' Bedroom ', $service ) );
	assert_same( '', ProfileRules::short_label( $t, '', array( 'note' => array( 'v' => 'gate code', 'by' => 'staff' ) ) ) );
	$v = ProfileTypes::for_industry( 'automotive' );
	assert_same( 'MH01AB1234', ProfileRules::short_label( $v, '', array( 'registration' => array( 'v' => 'MH01AB1234', 'by' => 'customer' ) ) ) );
} );
