<?php
/**
 * When a service reminder may be sent.
 *
 * The backlog rule matters most: without it, switching the reminder on would
 * email every customer whose service went overdue months ago, all at once.
 *
 * @package HVACB
 */

namespace HVACB\Tests;

use HVACB\Marketing\ServiceDueRules as R;

defined( 'HVACB_TESTING' ) || exit;

/** @return array One ServiceReturn row, with anything overridden. */
function service_row( array $change = array() ): array {
    return array_merge(
        array(
            'product_id' => 19,
            'name'       => 'Split AC Deep Cleaning',
            'days'       => 180,
            'base'       => '2026-07-14',
            'standard'   => '2027-01-10',
            'due'        => '2027-01-14',
            'override'   => '',
            'state'      => 'upcoming',
            'note'       => '',
        ),
        $change
    );
}

describe( 'ServiceDueRules: the lead time' );

test( 'it clamps the lead time to something sensible', static function (): void {
    assert_same( 0, R::lead_days( -5 ) );
    assert_same( 0, R::lead_days( 0 ) );
    assert_same( 7, R::lead_days( 7 ) );
    assert_same( 30, R::lead_days( 30 ) );
    assert_same( 30, R::lead_days( 400 ) );
    assert_same( 7, R::lead_days( '7' ) );
} );

test( 'the reminder is off until the owner turns it on', static function (): void {
    $fresh = R::settings( array() );
    assert_false( $fresh['enabled'], 'a new email must not start sending on its own' );
    assert_same( 7, $fresh['lead_days'] );
    assert_false( R::settings( 'not an array' )['enabled'] );
} );

test( 'it normalises what was stored', static function (): void {
    $saved = R::settings( array( 'enabled' => 1, 'lead_days' => '400' ) );
    assert_true( $saved['enabled'] );
    assert_same( 30, $saved['lead_days'] );
} );

describe( 'ServiceDueRules: counting days' );

test( 'it counts forwards and backwards', static function (): void {
    assert_same( 4, R::days_between( '2027-01-10', '2027-01-14' ) );
    assert_same( 0, R::days_between( '2027-01-10', '2027-01-10' ) );
    assert_same( -9, R::days_between( '2027-01-10', '2027-01-01' ) );
} );

test( 'it refuses anything that is not a date', static function (): void {
    assert_same( null, R::days_between( '2027-01-10', 'soon' ) );
    assert_same( null, R::days_between( '', '2027-01-10' ) );
    assert_same( null, R::days_between( '10-01-2027', '2027-01-10' ) );
} );

describe( 'ServiceDueRules: whether to write today' );

test( 'it sends inside the lead time, and on the day itself', static function (): void {
    assert_true( R::decide( service_row(), '2027-01-10', 7 )['send'] );
    assert_true( R::decide( service_row( array( 'due' => '2027-01-10', 'state' => 'due' ) ), '2027-01-10', 7 )['send'] );
} );

test( 'it waits while the service is still far off', static function (): void {
    $decision = R::decide( service_row( array( 'due' => '2027-03-01' ) ), '2027-01-10', 7 );
    assert_false( $decision['send'] );
    assert_same( 'not_due_yet', $decision['reason'] );
    assert_same( 50, $decision['days'] );
} );

test( 'a zero lead time waits for the due day', static function (): void {
    assert_same( 'not_due_yet', R::decide( service_row(), '2027-01-10', 0 )['reason'] );
    assert_true( R::decide( service_row( array( 'due' => '2027-01-10' ) ), '2027-01-10', 0 )['send'] );
} );

test( 'it still writes to someone recently overdue', static function (): void {
    $decision = R::decide( service_row( array( 'due' => '2027-01-01', 'state' => 'overdue' ) ), '2027-01-10', 7 );
    assert_true( $decision['send'] );
    assert_same( -9, $decision['days'] );
} );

test( 'it refuses a long overdue backlog, so switching on sends no flood', static function (): void {
    $decision = R::decide( service_row( array( 'due' => '2026-06-01', 'state' => 'overdue' ) ), '2027-01-10', 7 );
    assert_false( $decision['send'] );
    assert_same( 'overdue_for_too_long_to_write_now', $decision['reason'] );
} );

test( 'the backlog edge is exactly the grace period', static function (): void {
    // 30 days overdue is still written to; 31 is not.
    assert_true( R::decide( service_row( array( 'due' => '2026-12-11' ) ), '2027-01-10', 7 )['send'] );
    assert_false( R::decide( service_row( array( 'due' => '2026-12-10' ) ), '2027-01-10', 7 )['send'] );
} );

test( 'it respects what the booking page already decided', static function (): void {
    $cases = array(
        'a_later_visit_restarted_this_cycle'   => array( 'state' => 'later' ),
        'already_booked_again'                 => array( 'state' => 'booked' ),
        'reminder_turned_off_for_this_booking' => array( 'state' => 'off' ),
    );
    foreach ( $cases as $reason => $change ) {
        $decision = R::decide( service_row( $change ), '2027-01-10', 7 );
        assert_false( $decision['send'], $reason . ' was sent' );
        assert_same( $reason, $decision['reason'] );
    }
} );

test( 'an override set to off wins even when the state looks due', static function (): void {
    $decision = R::decide( service_row( array( 'state' => 'due', 'override' => 'off' ) ), '2027-01-10', 7 );
    assert_false( $decision['send'] );
    assert_same( 'reminder_turned_off_for_this_booking', $decision['reason'] );
} );

test( 'a service with no interval is never reminded', static function (): void {
    assert_same( 'this_service_has_no_return_interval', R::decide( service_row( array( 'days' => 0 ) ), '2027-01-10', 7 )['reason'] );
} );

test( 'it refuses a due date it cannot read', static function (): void {
    assert_same( 'no_usable_due_date', R::decide( service_row( array( 'due' => 'soon' ) ), '2027-01-10', 7 )['reason'] );
    assert_same( 'no_usable_due_date', R::decide( service_row( array( 'due' => '' ) ), '2027-01-10', 7 )['reason'] );
    assert_same( 'no_usable_due_date', R::decide( service_row(), 'today', 7 )['reason'] );
} );

describe( 'ServiceDueRules: one reminder per due date' );

test( 'the key identifies this booking, this service and this due date', static function (): void {
    assert_same( array( 412, 19, '2027-01-14' ), R::dedupe_parts( 412, service_row() ) );
} );

test( 'a changed due date is a different reminder', static function (): void {
    $moved = R::dedupe_parts( 412, service_row( array( 'due' => '2027-02-01' ) ) );
    assert_true( R::dedupe_parts( 412, service_row() ) !== $moved );
} );

describe( 'ServiceDueRules: its own smoke check' );

test( 'every synthetic check passes', static function (): void {
    $smoke = R::smoke();
    assert_same( array(), $smoke['failed_checks'] );
    assert_true( $smoke['success'] );
} );
