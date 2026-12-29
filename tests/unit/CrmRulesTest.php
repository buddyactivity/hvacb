<?php
/**
 * CRM identity and ownership: which contact a booking may claim, who owns the
 * contact and the deal, and the sync retry schedule.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Integrations\BitCRM\CrmRules;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Integrations\BitCRM\CrmRules' );

test( 'an id already stored on the booking is reused, as a retry needs', function () {
	assert_same( array( 'action' => 'reuse', 'contact_id' => 42 ), CrmRules::contact( false, 42, 0 ) );
	assert_same( array( 'action' => 'reuse', 'contact_id' => 42 ), CrmRules::contact( true, 42, 99 ), 'the booking id wins over a lookup' );
} );

test( 'a verified customer may claim the contact found by their email', function () {
	assert_same( array( 'action' => 'reuse', 'contact_id' => 99 ), CrmRules::contact( true, 0, 99 ) );
} );

test( 'an unverified customer may NOT claim someone else by email', function () {
	assert_same( array( 'action' => 'create', 'contact_id' => 0 ), CrmRules::contact( false, 0, 99 ), 'claiming an identity needs verification' );
} );

test( 'with nothing to go on a new contact is created', function () {
	assert_same( array( 'action' => 'create', 'contact_id' => 0 ), CrmRules::contact( true, 0, 0 ) );
	assert_same( array( 'action' => 'create', 'contact_id' => 0 ), CrmRules::contact( false, 0, 0 ) );
} );

test( 'the deal goes to the assigned team member when staff assignment is on', function () {
	assert_same( 5, CrmRules::owners( true, 5, 9, 0 )['deal'] );
} );

test( 'the deal falls back to the account owner, then to the current contact owner', function () {
	assert_same( 9, CrmRules::owners( false, 5, 9, 3 )['deal'], 'staff assignment off: the account owner takes it' );
	assert_same( 3, CrmRules::owners( false, 5, 0, 3 )['deal'], 'no account owner: the existing contact owner' );
	assert_same( 0, CrmRules::owners( false, 0, 0, 0 )['deal'] );
} );

test( 'staff assignment with nobody assigned still falls back', function () {
	assert_same( 9, CrmRules::owners( true, 0, 9, 3 )['deal'] );
} );

test( 'an unowned contact is given to the account owner', function () {
	assert_same( 9, CrmRules::owners( false, 5, 9, 0 )['contact'] );
} );

test( 'a contact that already has an owner is left alone', function () {
	assert_same( 0, CrmRules::owners( false, 5, 9, 3 )['contact'], 'zero means do not change the owner' );
} );

test( 'keep_usual hands the contact to the team member who usually looks after them', function () {
	assert_same( 7, CrmRules::owners( true, 5, 9, 3, true, 7 )['contact'] );
} );

test( 'keep_usual does not rewrite an owner who is already the usual one', function () {
	assert_same( 0, CrmRules::owners( true, 5, 9, 7, true, 7 )['contact'] );
} );

test( 'keep_usual leaves a never-served contact unowned until someone serves them', function () {
	assert_same( 0, CrmRules::owners( true, 5, 9, 3, true, 0 )['contact'], 'an existing owner stands' );
	assert_same( 5, CrmRules::owners( true, 5, 9, 0, true, 0 )['contact'], 'nobody yet: the person serving them now takes it' );
} );

test( 'owners coerces negative ids rather than passing them on', function () {
	$r = CrmRules::owners( true, -5, -9, -3 );
	assert_same( 5, $r['deal'] );
	assert_true( $r['contact'] >= 0 );
} );

test( 'split_name separates a first and last name', function () {
	assert_same( array( 'first' => 'Asha', 'last' => 'Rao', 'single' => false ), CrmRules::split_name( 'Asha Rao' ) );
} );

test( 'split_name keeps every later part as the last name', function () {
	assert_same( array( 'first' => 'Asha', 'last' => 'Devi Rao', 'single' => false ), CrmRules::split_name( 'Asha Devi Rao' ) );
} );

test( 'split_name flags a single name, which Bit CRM must handle specially', function () {
	assert_same( array( 'first' => 'Asha', 'last' => '', 'single' => true ), CrmRules::split_name( 'Asha' ) );
} );

test( 'split_name collapses stray whitespace', function () {
	assert_same( array( 'first' => 'Asha', 'last' => 'Rao', 'single' => false ), CrmRules::split_name( "  Asha \t  Rao \n" ) );
} );

test( 'split_name handles an empty name without inventing one', function () {
	assert_same( array( 'first' => '', 'last' => '', 'single' => false ), CrmRules::split_name( '' ) );
	assert_same( array( 'first' => '', 'last' => '', 'single' => false ), CrmRules::split_name( '    ' ) );
} );

test( 'retry_delay backs off over four attempts then gives up', function () {
	assert_same( 60, CrmRules::retry_delay( 1 ) );
	assert_same( 300, CrmRules::retry_delay( 2 ) );
	assert_same( 1800, CrmRules::retry_delay( 3 ) );
	assert_same( 7200, CrmRules::retry_delay( 4 ) );
	assert_same( 0, CrmRules::retry_delay( 5 ), 'zero means stop and let a person look' );
} );

test( 'retry_delay gives up on a nonsense attempt count rather than retrying forever', function () {
	assert_same( 0, CrmRules::retry_delay( 0 ) );
	assert_same( 0, CrmRules::retry_delay( -1 ) );
	assert_same( 0, CrmRules::retry_delay( 999 ) );
} );

test( 'retry_delay always increases while it is still retrying', function () {
	$last = 0;
	for ( $i = 1; $i <= 4; $i++ ) {
		$d = CrmRules::retry_delay( $i );
		assert_true( $d > $last, 'attempt ' . $i . ' waits longer than the one before' );
		$last = $d;
	}
} );

test( 'estimate lines on an open enquiry are marked as not yet priced', function () {
	$lines = array(
		array( 'key' => 'a', 'pricing_mode' => 'estimate' ),
		array( 'key' => 'b', 'pricing_mode' => 'fixed' ),
		array( 'key' => 'c' ),
	);
	$out = CrmRules::mark_estimates( $lines );
	assert_true( ! empty( $out[0]['estimate_pending'] ) );
	assert_true( empty( $out[1]['estimate_pending'] ), 'a fixed price is a real price' );
	assert_true( empty( $out[2]['estimate_pending'] ), 'no pricing_mode defaults to fixed' );
} );
