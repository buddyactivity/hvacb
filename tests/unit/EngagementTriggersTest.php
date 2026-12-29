<?php
/**
 * The engagement registry and its pure rules.
 *
 * These names are load-bearing: a live MailerPress workflow listens to the two
 * hook strings asserted below, so a rename here would silently stop a campaign.
 *
 * @package HVACB
 */

namespace HVACB\Tests;

use HVACB\Marketing\EngagementTriggers as T;

defined( 'HVACB_TESTING' ) || exit;

describe( 'EngagementTriggers: the registry' );

test( 'the two live hook names are unchanged', static function (): void {
    assert_same( 'mailerpress_custom_hvacb_winback_ready', T::hook( 'winback' ) );
    assert_same( 'mailerpress_custom_hvacb_referral_qualified', T::hook( 'referrals' ) );
} );

test( 'the service reminder hook is registered', static function (): void {
    assert_same( 'mailerpress_custom_hvacb_service_due', T::hook( 'repeat_bookings' ) );
} );

test( 'every hook carries the shared prefix', static function (): void {
    foreach ( T::hooks() as $program => $hook ) {
        assert_same( 0, strpos( $hook, T::HOOK_PREFIX ), $program . ' is not prefixed' );
    }
} );

test( 'an unknown program has no hook and is not supported', static function (): void {
    assert_same( '', T::hook( 'no_such_program' ) );
    assert_false( T::supports( 'no_such_program' ) );
    assert_same( '', T::program_for_hook( 'some_other_plugin_hook' ) );
} );

test( 'a hook maps back to its own program', static function (): void {
    foreach ( T::programs() as $program ) {
        assert_same( $program, T::program_for_hook( T::hook( $program ) ) );
    }
} );

test( 'only the reward-backed programs need a reward', static function (): void {
    assert_true( T::needs_reward( 'winback' ) );
    assert_true( T::needs_reward( 'referrals' ) );
    assert_false( T::needs_reward( 'repeat_bookings' ) );
    assert_same( 'winback_enabled', T::reward_flag( 'winback' ) );
    assert_same( 'referral_enabled', T::reward_flag( 'referrals' ) );
    assert_same( '', T::reward_flag( 'repeat_bookings' ) );
} );

describe( 'EngagementTriggers: the send gate' );

/** @return array<string,mixed> Everything in order, so each test spoils one thing. */
function engagement_facts( array $change = array() ): array {
    return array_merge(
        array(
            'program'        => 'winback',
            'valid_email'    => true,
            'already_sent'   => false,
            'requested'      => true,
            'reward_ready'   => true,
            'workflow_ready' => true,
            'verified'       => true,
            'subscribed'     => true,
            'open_case'      => false,
            'card_ready'     => true,
        ),
        $change
    );
}

test( 'it allows a send when every condition is met', static function (): void {
    $decision = T::decide( engagement_facts() );
    assert_true( $decision['allow'] );
    assert_same( 'eligible', $decision['reason'] );
} );

test( 'it refuses, and says why, for each condition', static function (): void {
    $cases = array(
        'unsupported_program'             => array( 'program' => 'nope' ),
        'invalid_email'                   => array( 'valid_email' => false ),
        'already_sent'                    => array( 'already_sent' => true ),
        'marketing_program_not_requested' => array( 'requested' => false ),
        'reward_program_disabled'         => array( 'reward_ready' => false ),
        'linked_workflow_not_active'      => array( 'workflow_ready' => false ),
        'unverified'                      => array( 'verified' => false ),
        'marketing_consent_required'      => array( 'subscribed' => false ),
        'unresolved_case'                 => array( 'open_case' => true ),
        'card_condition_not_met'          => array( 'card_ready' => false ),
    );
    foreach ( $cases as $reason => $change ) {
        $decision = T::decide( engagement_facts( $change ) );
        assert_false( $decision['allow'], $reason . ' was allowed' );
        assert_same( $reason, $decision['reason'] );
    }
} );

test( 'it fails closed when a fact was never supplied', static function (): void {
    $decision = T::decide( array( 'program' => 'winback' ) );
    assert_false( $decision['allow'] );
    $missing_card = engagement_facts();
    unset( $missing_card['card_ready'] );
    assert_same( 'card_condition_not_met', T::decide( $missing_card )['reason'] );
} );

test( 'a program with no reward skips the reward check', static function (): void {
    $facts = engagement_facts( array( 'program' => 'repeat_bookings', 'reward_ready' => false ) );
    assert_true( T::decide( $facts )['allow'] );
} );

test( 'consent is still required for a program with no reward', static function (): void {
    $facts = engagement_facts( array( 'program' => 'repeat_bookings', 'reward_ready' => false, 'subscribed' => false ) );
    assert_same( 'marketing_consent_required', T::decide( $facts )['reason'] );
} );

describe( 'EngagementTriggers: the ledger key' );

test( 'it reads as a sentence an owner could follow', static function (): void {
    assert_same( 'engage:repeat_bookings:412:19:2027-01-14', T::dedupe_key( 'repeat_bookings', array( 412, 19, '2027-01-14' ) ) );
} );

test( 'it drops empty and non-scalar parts', static function (): void {
    assert_same( 'engage:winback:7', T::dedupe_key( 'winback', array( '', 7, null, array( 1, 2 ) ) ) );
} );

test( 'it lower-cases and replaces anything unsafe', static function (): void {
    assert_same( 'engage:winback:ab-cd', T::dedupe_key( 'winback', array( 'AB cd' ) ) );
    assert_same( 'engage:winback:a-b', T::dedupe_key( 'winback', array( 'a/b' ) ) );
} );

test( 'it needs a program', static function (): void {
    assert_same( '', T::dedupe_key( '', array( 1 ) ) );
    assert_same( '', T::dedupe_key( '///', array( 1 ) ) );
} );

test( 'a program with no parts still has a key', static function (): void {
    assert_same( 'engage:winback', T::dedupe_key( 'winback' ) );
} );

test( 'a long key fits the column and stays unique', static function (): void {
    $long  = T::dedupe_key( 'winback', array( str_repeat( 'x', 400 ) ) );
    $other = T::dedupe_key( 'winback', array( str_repeat( 'x', 400 ) . 'y' ) );
    assert_same( T::KEY_MAX, strlen( $long ) );
    assert_true( $long !== $other );
    assert_same( 0, strpos( $long, 'engage:winback:' ) );
} );

describe( 'EngagementTriggers: scanning in slices' );

test( 'it takes one batch at a time', static function (): void {
    assert_same( array( 'from' => 0, 'size' => 50, 'next' => 50, 'done' => false ), T::slice( 120, 0, 50 ) );
    assert_same( array( 'from' => 50, 'size' => 50, 'next' => 100, 'done' => false ), T::slice( 120, 50, 50 ) );
} );

test( 'the last batch finishes and resets the cursor', static function (): void {
    assert_same( array( 'from' => 100, 'size' => 20, 'next' => 0, 'done' => true ), T::slice( 120, 100, 50 ) );
} );

test( 'it copes with an empty set and a stale cursor', static function (): void {
    assert_same( array( 'from' => 0, 'size' => 0, 'next' => 0, 'done' => true ), T::slice( 0, 0, 50 ) );
    assert_same( array( 'from' => 120, 'size' => 0, 'next' => 0, 'done' => true ), T::slice( 120, 200, 50 ) );
    assert_same( array( 'from' => 0, 'size' => 1, 'next' => 1, 'done' => false ), T::slice( 120, -5, 1 ) );
} );

test( 'a batch size below one still moves forward', static function (): void {
    assert_same( array( 'from' => 0, 'size' => 1, 'next' => 1, 'done' => false ), T::slice( 10, 0, 0 ) );
} );

test( 'the time budget stops a long run', static function (): void {
    assert_false( T::out_of_time( 100.0, 110.0, 20.0 ) );
    assert_true( T::out_of_time( 100.0, 120.0, 20.0 ) );
    assert_true( T::out_of_time( 100.0, 100.2, 0.0 ), 'a zero budget still has a floor' );
} );

describe( 'EngagementTriggers: its own smoke check' );

test( 'every synthetic check passes', static function (): void {
    $smoke = T::smoke();
    assert_same( array(), $smoke['failed_checks'] );
    assert_true( $smoke['success'] );
    assert_true( $smoke['passed_checks'] >= 30 );
} );
