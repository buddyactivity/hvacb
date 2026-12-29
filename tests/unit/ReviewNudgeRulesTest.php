<?php
/**
 * When a review follow-up may be sent.
 *
 * The invitation itself already ships inside the completed email, so the only
 * thing tested here is the follow-up: never before the lead, never after the
 * age limit, and never to somebody who already opened the invitation.
 *
 * @package HVACB
 */

namespace HVACB\Tests;

use HVACB\Marketing\ReviewNudgeRules as R;

defined( 'HVACB_TESTING' ) || exit;

/** @return array One candidate row, with anything overridden. */
function nudge_row( array $change = array() ): array {
    return array_merge( array( 'completed_on' => '2026-11-25', 'engaged' => false ), $change );
}

describe( 'ReviewNudgeRules: the send window' );

test( 'it sends once the lead has passed', function () {
    assert_true( R::decide( nudge_row(), '2026-12-01', 5 )['send'] );
} );

test( 'it sends on the lead day itself', function () {
    assert_true( R::decide( nudge_row( array( 'completed_on' => '2026-11-26' ) ), '2026-12-01', 5 )['send'] );
} );

test( 'it waits when the lead is one day short', function () {
    $out = R::decide( nudge_row( array( 'completed_on' => '2026-11-27' ) ), '2026-12-01', 5 );
    assert_false( $out['send'] );
    assert_same( 'not_due_yet', $out['reason'] );
} );

test( 'it sends at the age limit but not one day past it', function () {
    assert_true( R::decide( nudge_row( array( 'completed_on' => '2026-11-01' ) ), '2026-12-01', 5 )['send'] );
    $out = R::decide( nudge_row( array( 'completed_on' => '2026-10-31' ) ), '2026-12-01', 5 );
    assert_false( $out['send'] );
    assert_same( 'finished_too_long_ago', $out['reason'] );
} );

test( 'a long lead still sends inside the window', function () {
    assert_true( R::decide( nudge_row( array( 'completed_on' => '2026-11-10' ) ), '2026-12-01', 21 )['send'] );
} );

test( 'it reports how old the job is', function () {
    assert_same( 6, R::decide( nudge_row(), '2026-12-01', 5 )['age'] );
} );

describe( 'ReviewNudgeRules: who is left alone' );

test( 'a customer who opened the invitation is never chased', function () {
    $out = R::decide( nudge_row( array( 'engaged' => true ) ), '2026-12-01', 5 );
    assert_false( $out['send'] );
    assert_same( 'customer_already_opened_the_invitation', $out['reason'] );
} );

test( 'opening it outranks every other condition', function () {
    // Perfectly inside the window in all other respects.
    assert_false( R::decide( nudge_row( array( 'completed_on' => '2026-11-26', 'engaged' => true ) ), '2026-12-01', 5 )['send'] );
} );

test( 'a completion date in the future does not send', function () {
    $out = R::decide( nudge_row( array( 'completed_on' => '2026-12-05' ) ), '2026-12-01', 5 );
    assert_false( $out['send'] );
    assert_same( 'completion_date_is_in_the_future', $out['reason'] );
} );

describe( 'ReviewNudgeRules: failing closed' );

test( 'a missing date does not send', function () {
    $out = R::decide( nudge_row( array( 'completed_on' => '' ) ), '2026-12-01', 5 );
    assert_false( $out['send'] );
    assert_same( 'no_completion_date', $out['reason'] );
} );

test( 'a broken date does not send', function () {
    foreach ( array( 'not-a-date', '0000-00-00', '2026-13-45', '25-11-2026' ) as $bad ) {
        assert_false( R::decide( nudge_row( array( 'completed_on' => $bad ) ), '2026-12-01', 5 )['send'], $bad );
    }
} );

test( 'a row with no keys at all does not send', function () {
    assert_false( R::decide( array(), '2026-12-01', 5 )['send'] );
} );

test( 'a broken today does not send', function () {
    assert_false( R::decide( nudge_row(), 'rubbish', 5 )['send'] );
} );

describe( 'ReviewNudgeRules: the owner settings' );

test( 'it is off until the owner turns it on', function () {
    assert_false( R::settings( array() )['enabled'] );
    assert_false( R::settings( array( 'lead_days' => 7 ) )['enabled'] );
    assert_true( R::settings( array( 'enabled' => true ) )['enabled'] );
} );

test( 'it normalises what was stored', function () {
    assert_same( R::DEFAULT_LEAD, R::settings( array() )['lead_days'] );
    assert_same( R::DEFAULT_CAP, R::settings( array() )['daily_cap'] );
    assert_false( R::settings( 'nonsense' )['enabled'] );
} );

test( 'the lead is clamped into a sane range', function () {
    assert_same( R::MIN_LEAD, R::lead_days( -1 ) );
    assert_same( R::MIN_LEAD, R::lead_days( 0 ) );
    assert_same( R::MAX_LEAD, R::lead_days( 999 ) );
    assert_same( 9, R::lead_days( 9 ) );
} );

test( 'the daily cap is bounded on both sides', function () {
    assert_same( 1, R::settings( array( 'daily_cap' => -5 ) )['daily_cap'] );
    assert_same( 1, R::settings( array( 'daily_cap' => 0 ) )['daily_cap'] );
    assert_same( R::MAX_CAP, R::settings( array( 'daily_cap' => 10000 ) )['daily_cap'] );
    assert_same( 25, R::settings( array( 'daily_cap' => 25 ) )['daily_cap'] );
} );

describe( 'ReviewNudgeRules: counting days' );

test( 'it counts both directions', function () {
    assert_same( 6, R::days_between( '2026-11-25', '2026-12-01' ) );
    assert_same( -6, R::days_between( '2026-12-01', '2026-11-25' ) );
    assert_same( 0, R::days_between( '2026-12-01', '2026-12-01' ) );
} );

test( 'it is not thrown off by a month boundary', function () {
    assert_same( 31, R::days_between( '2026-11-01', '2026-12-02' ) );
} );

test( 'it refuses anything that is not a date', function () {
    assert_same( null, R::days_between( 'rubbish', '2026-12-01' ) );
    assert_same( null, R::days_between( '2026-12-01', '' ) );
    assert_same( null, R::days_between( '0000-00-00', '2026-12-01' ) );
} );

describe( 'ReviewNudgeRules: the dedupe key' );

test( 'it identifies one booking only, once ever', function () {
    assert_same( array( 'b', '7' ), R::dedupe_parts( 7 ) );
    assert_false( R::dedupe_parts( 7 ) === R::dedupe_parts( 8 ) );
} );

describe( 'ReviewNudgeRules: its own smoke check' );

test( 'every synthetic check passes', function () {
    $smoke = R::smoke();
    assert_same( array(), $smoke['failed_checks'] );
    assert_true( $smoke['success'] );
    assert_true( $smoke['passed_checks'] >= 20 );
} );
