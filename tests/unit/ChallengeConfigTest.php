<?php
/**
 * Challenges: what an owner may type into a challenge definition.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Challenges\ChallengeConfig as C;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Challenges\ChallengeConfig' );

function chc_input( array $over = array() ): array {
	return array_merge( array(
		'name' => 'Most visits this month', 'recurrence' => 'monthly', 'anchor' => '2027-01-01', 'timezone' => 'America/Chicago', 'grace_days' => 7,
		'mode' => 'ranked', 'rank_by' => 'count', 'max_winners' => 3,
		'tiers' => array( array( 'qty' => 3, 'prize' => array( 'kind' => 'points', 'points' => '100' ) ) ),
	), $over );
}

function chc_run( array $in ): array {
	return C::normalize( $in, 2, 'USD', 90, 'UTC', static function ( $id ) { return array(); } );
}

test( 'a clean ranked challenge is accepted', function () {
	$r = chc_run( chc_input() );
	assert_same( array(), $r['errors'] );
	assert_true( $r['ok'] );
	assert_same( 1, count( $r['config']['tiers'] ) );
} );

test( 'a random draw with prizes is accepted', function () {
	$r = chc_run( chc_input( array( 'mode' => 'random', 'rank_by' => '' ) ) );
	assert_same( array(), $r['errors'] );
	assert_same( 'random', $r['selection']['mode'] );
} );

test( 'a name is required', function () {
	$r = chc_run( chc_input( array( 'name' => '  ' ) ) );
	assert_true( in_array( 'name_required', $r['errors'], true ) );
} );

test( 'an unknown timezone or recurrence is refused', function () {
	assert_false( chc_run( chc_input( array( 'timezone' => 'Mars/Base' ) ) )['ok'] );
	assert_false( chc_run( chc_input( array( 'recurrence' => 'hourly' ) ) )['ok'] );
} );

test( 'a missing prize or an unsupported prize kind is refused', function () {
	assert_false( chc_run( chc_input( array( 'tiers' => array() ) ) )['ok'] );
	$r = chc_run( chc_input( array( 'tiers' => array( array( 'qty' => 1, 'prize' => array( 'kind' => 'scratch' ) ) ) ) ) );
	assert_true( in_array( 'prize_kind_invalid', $r['errors'], true ) );
} );

test( 'more than five prize tiers is refused', function () {
	$t = array( 'qty' => 1, 'prize' => array( 'kind' => 'points', 'points' => '10' ) );
	$r = chc_run( chc_input( array( 'max_winners' => 6, 'tiers' => array( $t, $t, $t, $t, $t, $t ) ) ) );
	assert_true( in_array( 'too_many_tiers', $r['errors'], true ) );
} );

test( 'results email defaults to off and is only on when asked for', function () {
	assert_same( 'off', chc_run( chc_input() )['config']['results_email'] );
	assert_same( 'qualified', chc_run( chc_input( array( 'results_email' => 'qualified' ) ) )['config']['results_email'] );
	assert_same( 'off', chc_run( chc_input( array( 'results_email' => 'everyone' ) ) )['config']['results_email'] );
} );

test( 'money fields are read as decimal text in major units', function () {
	$r = chc_run( chc_input( array( 'min_spend' => '25.50' ) ) );
	assert_same( 2550, $r['config']['min_spend_minor'] );
	assert_true( in_array( 'min_spend_invalid', chc_run( chc_input( array( 'min_spend' => 'abc' ) ) )['errors'], true ) );
} );

describe( 'Challenges schema' );

test( 'schema 30 defines the five challenge tables with their uniqueness guards', function () {
	$t = \HVACB\Database\Schema::tables();
	foreach ( array( 'challenges', 'challenge_rounds', 'challenge_orders', 'challenge_entries', 'challenge_allocations' ) as $k ) {
		assert_true( isset( $t[ $k ] ), $k );
	}
	assert_true( false !== strpos( $t['challenge_rounds'], 'UNIQUE KEY round_key' ) );
	assert_true( false !== strpos( $t['challenge_orders'], 'UNIQUE KEY round_order' ) );
	assert_true( false !== strpos( $t['challenge_allocations'], 'UNIQUE KEY alloc_key' ) );
	assert_true( false !== strpos( $t['challenge_allocations'], 'UNIQUE KEY round_contact' ) );
	assert_true( false !== strpos( $t['challenge_entries'], 'mail_state' ) );
	assert_same( 30, \HVACB\Database\Schema::VERSION );
} );
