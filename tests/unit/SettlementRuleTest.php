<?php
/**
 * One definition of "settled", the payment state badge, and the balance due.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Commerce\SettlementRule;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Commerce\SettlementRule' );

test( 'a fully paid order is settled', function () {
	assert_true( SettlementRule::is_settled( 10000, 10000, 0 ) );
} );

test( 'an overpayment is settled', function () {
	assert_true( SettlementRule::is_settled( 10000, 12000, 0 ) );
} );

test( 'a part-paid order is not settled', function () {
	assert_false( SettlementRule::is_settled( 10000, 4000, 0 ) );
	assert_false( SettlementRule::is_settled( 10000, 9999, 0 ), 'one paisa short is still short' );
} );

test( 'a zero total settles at once, as a plan visit does', function () {
	assert_true( SettlementRule::is_settled( 0, 0, 0 ) );
} );

test( 'a zero total with a refund against it is not settled', function () {
	assert_false( SettlementRule::is_settled( 0, 0, 500 ), 'money went out and nothing is owed: that needs a person' );
} );

test( 'a refund that pulls the net below the total unsettles the order', function () {
	assert_false( SettlementRule::is_settled( 10000, 10000, 1 ) );
	assert_true( SettlementRule::is_settled( 10000, 11000, 1000 ), 'net still covers the total' );
} );

test( 'a pending customer payment report blocks settlement however much is paid', function () {
	assert_false( SettlementRule::is_settled( 10000, 10000, 0, true ) );
} );

test( 'a cancelled order is never settled', function () {
	assert_false( SettlementRule::is_settled( 10000, 10000, 0, false, true ) );
	assert_false( SettlementRule::is_settled( 0, 0, 0, false, true ) );
} );

test( 'state() reports unpaid, partial and paid', function () {
	assert_same( SettlementRule::UNPAID, SettlementRule::state( 10000, 0, 0 ) );
	assert_same( SettlementRule::PARTIAL, SettlementRule::state( 10000, 4000, 0 ) );
	assert_same( SettlementRule::PAID, SettlementRule::state( 10000, 10000, 0 ) );
	assert_same( SettlementRule::PAID, SettlementRule::state( 10000, 12000, 0 ) );
} );

test( 'state() calls a zero total paid', function () {
	assert_same( SettlementRule::PAID, SettlementRule::state( 0, 0, 0 ) );
} );

test( 'state() distinguishes a part refund from a full one', function () {
	assert_same( SettlementRule::PART_REFUNDED, SettlementRule::state( 10000, 10000, 4000 ) );
	assert_same( SettlementRule::REFUNDED, SettlementRule::state( 10000, 10000, 10000 ) );
	assert_same( SettlementRule::REFUNDED, SettlementRule::state( 10000, 10000, 12000 ), 'refunded more than taken is still refunded' );
} );

test( 'any refund outranks the paid badge', function () {
	assert_same( SettlementRule::PART_REFUNDED, SettlementRule::state( 10000, 10000, 1 ) );
} );

test( 'balance_due is what is still owed, and never negative', function () {
	assert_same( 10000, SettlementRule::balance_due( 10000, 0, 0 ) );
	assert_same( 6000, SettlementRule::balance_due( 10000, 4000, 0 ) );
	assert_same( 0, SettlementRule::balance_due( 10000, 10000, 0 ) );
	assert_same( 0, SettlementRule::balance_due( 10000, 12000, 0 ), 'an overpayment is not a negative balance' );
} );

test( 'a refund puts the balance back on the customer', function () {
	assert_same( 4000, SettlementRule::balance_due( 10000, 10000, 4000 ) );
} );
