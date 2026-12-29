<?php
/**
 * The registry of engagement programs, and the pure rules around them.
 *
 * Nothing here touches WordPress, the database, MailerPress or email. It is the
 * decision layer that EngagementLedger, EngagementScanner and each card's own
 * scan ask before anything is sent, so every rule can be unit tested on a plain
 * PHP binary with no WordPress present.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class EngagementTriggers {

    const VERSION = 1;

    /** Every HVACB event MailerPress may listen to shares this hook prefix. */
    const HOOK_PREFIX = 'mailerpress_custom_hvacb_';

    /** The send ledger records one row per signal under this key prefix. */
    const KEY_PREFIX = 'engage:';

    /** hvacb_booking_activity.dedupe_key is varchar(191). */
    const KEY_MAX = 191;

    /**
     * Program key => its hook suffix and the reward programme it depends on.
     *
     * An empty reward_flag means the program needs no loyalty reward configured.
     * Keys must match HVACB\Marketing\MarketingPrograms::definitions(), and the
     * two hooks below must stay byte-identical to the constants on
     * EngagementCoordinator, because a live MailerPress workflow listens to them.
     *
     * @var array<string,array{hook:string,reward_flag:string}>
     */
    private static $programs = array(
        'winback'         => array( 'hook' => 'winback_ready', 'reward_flag' => 'winback_enabled' ),
        'referrals'       => array( 'hook' => 'referral_qualified', 'reward_flag' => 'referral_enabled' ),
        'repeat_bookings' => array( 'hook' => 'service_due', 'reward_flag' => '' ),
        'welcome'         => array( 'hook' => 'welcome_new', 'reward_flag' => '' ),
        'first_thanks'    => array( 'hook' => 'first_booking_thanks', 'reward_flag' => '' ),
        'second_nudge'    => array( 'hook' => 'second_booking_nudge', 'reward_flag' => '' ),
        'anniversary'     => array( 'hook' => 'first_visit_anniversary', 'reward_flag' => '' ),
        'service_announcement' => array( 'hook' => 'service_announcement', 'reward_flag' => '' ),
        'occasions'       => array( 'hook' => 'occasion_greeting', 'reward_flag' => '' ),
    );

    /** @return string[] Program keys, in registry order. */
    public static function programs(): array {
        return array_keys( self::$programs );
    }

    public static function supports( string $program ): bool {
        return isset( self::$programs[ $program ] );
    }

    /** The full custom hook name, or '' when the program is not in the registry. */
    public static function hook( string $program ): string {
        return self::supports( $program ) ? self::HOOK_PREFIX . self::$programs[ $program ]['hook'] : '';
    }

    /** @return array<string,string> Program key => full hook name. */
    public static function hooks(): array {
        $out = array();
        foreach ( self::programs() as $program ) {
            $out[ $program ] = self::hook( $program );
        }
        return $out;
    }

    /** '' when the program depends on no reward programme. */
    public static function reward_flag( string $program ): string {
        return self::supports( $program ) ? (string) self::$programs[ $program ]['reward_flag'] : '';
    }

    public static function needs_reward( string $program ): bool {
        return '' !== self::reward_flag( $program );
    }

    /** The program a hook belongs to, or '' when nothing claims it. */
    public static function program_for_hook( string $hook ): string {
        foreach ( self::hooks() as $program => $name ) {
            if ( $name === $hook ) {
                return (string) $program;
            }
        }
        return '';
    }

    /**
     * The ledger key for one signal. Pass ids and dates, never an email address:
     * the key is stored in an operational table an owner can read.
     *
     * @param string $program Program key.
     * @param array  $parts   Scalar parts that make this signal unique.
     */
    public static function dedupe_key( string $program, array $parts = array() ): string {
        $program = self::clean( $program );
        if ( '' === $program ) {
            return '';
        }
        $safe = array();
        foreach ( $parts as $part ) {
            if ( ! is_scalar( $part ) ) {
                continue;
            }
            $value = self::clean( (string) $part );
            if ( '' !== $value ) {
                $safe[] = $value;
            }
        }
        $key = self::KEY_PREFIX . $program . ( array() !== $safe ? ':' . implode( ':', $safe ) : '' );
        if ( strlen( $key ) <= self::KEY_MAX ) {
            return $key;
        }
        // Keep a readable head so the row still means something in the activity
        // log, and let a hash carry the rest, so two long keys cannot collide.
        $hash = substr( hash( 'sha256', $key ), 0, 32 );
        return substr( $key, 0, self::KEY_MAX - 33 ) . ':' . $hash;
    }

    /**
     * The one gate every engagement send passes through. Fails closed: a fact
     * that was never supplied counts as not met.
     *
     * @param array $facts {
     *     @type string $program        Program key.
     *     @type bool   $valid_email    The recipient address is a real address.
     *     @type bool   $already_sent   This exact signal is already in the ledger.
     *     @type bool   $requested      The owner asked for this program.
     *     @type bool   $reward_ready   The related reward programme is set up.
     *     @type bool   $workflow_ready MailerPress is linked, approved and safe.
     *     @type bool   $verified       The contact's address is verified.
     *     @type bool   $subscribed     The contact agreed to marketing.
     *     @type bool   $open_case      An unresolved complaint is open.
     *     @type bool   $card_ready     This card's own condition is met.
     * }
     * @return array{allow:bool,reason:string}
     */
    public static function decide( array $facts ): array {
        $deny = static function ( string $reason ): array {
            return array( 'allow' => false, 'reason' => $reason );
        };
        $program = isset( $facts['program'] ) ? (string) $facts['program'] : '';
        if ( ! self::supports( $program ) ) {
            return $deny( 'unsupported_program' );
        }
        if ( empty( $facts['valid_email'] ) ) {
            return $deny( 'invalid_email' );
        }
        if ( ! empty( $facts['already_sent'] ) ) {
            return $deny( 'already_sent' );
        }
        if ( empty( $facts['requested'] ) ) {
            return $deny( 'marketing_program_not_requested' );
        }
        if ( self::needs_reward( $program ) && empty( $facts['reward_ready'] ) ) {
            return $deny( 'reward_program_disabled' );
        }
        if ( empty( $facts['workflow_ready'] ) ) {
            return $deny( 'linked_workflow_not_active' );
        }
        if ( empty( $facts['verified'] ) ) {
            return $deny( 'unverified' );
        }
        if ( empty( $facts['subscribed'] ) ) {
            return $deny( 'marketing_consent_required' );
        }
        if ( ! empty( $facts['open_case'] ) ) {
            return $deny( 'unresolved_case' );
        }
        if ( empty( $facts['card_ready'] ) ) {
            return $deny( 'card_condition_not_met' );
        }
        return array( 'allow' => true, 'reason' => 'eligible' );
    }

    /**
     * Where the next slice of a scan starts and stops, so a scan can resume
     * tomorrow where it ran out of time today.
     *
     * @return array{from:int,size:int,next:int,done:bool}
     */
    public static function slice( int $total, int $cursor, int $size ): array {
        $total = max( 0, $total );
        $size  = max( 1, $size );
        $from  = max( 0, $cursor );
        if ( $from >= $total ) {
            // Nothing left: start again from the beginning on the next run.
            return array( 'from' => $total, 'size' => 0, 'next' => 0, 'done' => true );
        }
        $take = min( $size, $total - $from );
        $next = $from + $take;
        $done = $next >= $total;
        return array( 'from' => $from, 'size' => $take, 'next' => $done ? 0 : $next, 'done' => $done );
    }

    /** True once a scan has used its share of the request. */
    public static function out_of_time( float $started, float $now, float $budget ): bool {
        return ( $now - $started ) >= max( 0.1, $budget );
    }

    private static function clean( string $value ): string {
        $value = preg_replace( '/[^a-z0-9_-]+/', '-', strtolower( $value ) );
        return trim( (string) $value, '-' );
    }

    /**
     * Synthetic checks only: no WordPress, no database, no email, no customer data.
     *
     * @return array{success:bool,passed_checks:int,failed_checks:string[],checks:array<string,bool>}
     */
    public static function smoke(): array {
        $base = array(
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
        );
        $reason = static function ( array $change ) use ( $base ): string {
            return (string) self::decide( array_merge( $base, $change ) )['reason'];
        };
        $checks = array(
            'winback_hook_unchanged'         => 'mailerpress_custom_hvacb_winback_ready' === self::hook( 'winback' ),
            'referral_hook_unchanged'        => 'mailerpress_custom_hvacb_referral_qualified' === self::hook( 'referrals' ),
            'service_due_hook_registered'    => 'mailerpress_custom_hvacb_service_due' === self::hook( 'repeat_bookings' ),
            'every_hook_carries_the_prefix'  => self::every_hook_prefixed(),
            'unknown_program_has_no_hook'    => '' === self::hook( 'no_such_program' ),
            'hook_maps_back_to_its_program'  => 'referrals' === self::program_for_hook( self::hook( 'referrals' ) ),
            'reward_needed_for_winback'      => self::needs_reward( 'winback' ),
            'reward_needed_for_referrals'    => self::needs_reward( 'referrals' ),
            'no_reward_for_repeat_bookings'  => ! self::needs_reward( 'repeat_bookings' ),
            'eligible_when_everything_is_ok' => 'eligible' === $reason( array() ),
            'deny_unsupported_program'       => 'unsupported_program' === $reason( array( 'program' => 'nope' ) ),
            'deny_invalid_email'             => 'invalid_email' === $reason( array( 'valid_email' => false ) ),
            'deny_already_sent'              => 'already_sent' === $reason( array( 'already_sent' => true ) ),
            'deny_not_requested'             => 'marketing_program_not_requested' === $reason( array( 'requested' => false ) ),
            'deny_reward_not_set_up'         => 'reward_program_disabled' === $reason( array( 'reward_ready' => false ) ),
            'deny_workflow_not_active'       => 'linked_workflow_not_active' === $reason( array( 'workflow_ready' => false ) ),
            'deny_unverified'                => 'unverified' === $reason( array( 'verified' => false ) ),
            'deny_without_consent'           => 'marketing_consent_required' === $reason( array( 'subscribed' => false ) ),
            'deny_while_a_case_is_open'      => 'unresolved_case' === $reason( array( 'open_case' => true ) ),
            'deny_when_the_card_says_no'     => 'card_condition_not_met' === $reason( array( 'card_ready' => false ) ),
            'fails_closed_on_missing_facts'  => 'invalid_email' === (string) self::decide( array( 'program' => 'winback' ) )['reason'],
            'reward_gate_skipped_when_none'  => 'linked_workflow_not_active' === (string) self::decide( array_merge(
                $base,
                array( 'program' => 'repeat_bookings', 'reward_ready' => false, 'workflow_ready' => false )
            ) )['reason'],
            'key_is_readable'                => 'engage:repeat_bookings:412:19:2027-01-14' === self::dedupe_key(
                'repeat_bookings',
                array( 412, 19, '2027-01-14' )
            ),
            'key_ignores_empty_parts'        => 'engage:winback:7' === self::dedupe_key( 'winback', array( '', 7, null, array( 1 ) ) ),
            'key_is_lower_case_and_safe'     => 'engage:winback:ab-cd' === self::dedupe_key( 'winback', array( 'AB cd' ) ),
            'key_needs_a_program'            => '' === self::dedupe_key( '', array( 1 ) ),
            'long_key_fits_the_column'       => strlen( self::dedupe_key( 'winback', array( str_repeat( 'x', 400 ) ) ) ) === self::KEY_MAX,
            'long_keys_stay_unique'          => self::dedupe_key( 'winback', array( str_repeat( 'x', 400 ) ) )
                !== self::dedupe_key( 'winback', array( str_repeat( 'x', 400 ) . 'y' ) ),
            'slice_takes_one_batch'          => array( 'from' => 0, 'size' => 50, 'next' => 50, 'done' => false ) === self::slice( 120, 0, 50 ),
            'slice_finishes_the_last_batch'  => array( 'from' => 100, 'size' => 20, 'next' => 0, 'done' => true ) === self::slice( 120, 100, 50 ),
            'slice_resets_when_past_the_end' => array( 'from' => 120, 'size' => 0, 'next' => 0, 'done' => true ) === self::slice( 120, 200, 50 ),
            'slice_handles_an_empty_set'     => array( 'from' => 0, 'size' => 0, 'next' => 0, 'done' => true ) === self::slice( 0, 0, 50 ),
            'budget_not_spent_yet'           => ! self::out_of_time( 100.0, 110.0, 20.0 ),
            'budget_spent'                   => self::out_of_time( 100.0, 120.5, 20.0 ),
        );
        // Inside WordPress the live constants must still agree with the registry.
        if ( class_exists( '\HVACB\Marketing\EngagementCoordinator' ) ) {
            $checks['coordinator_winback_hook_matches']  = EngagementCoordinator::WINBACK_HOOK === self::hook( 'winback' );
            $checks['coordinator_referral_hook_matches'] = EngagementCoordinator::REFERRAL_HOOK === self::hook( 'referrals' );
        }
        $failed = array_keys( array_filter( $checks, static function ( $ok ): bool {
            return ! $ok;
        } ) );
        return array(
            'success'       => array() === $failed,
            'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed,
            'checks'        => $checks,
        );
    }

    private static function every_hook_prefixed(): bool {
        foreach ( self::hooks() as $name ) {
            if ( 0 !== strpos( (string) $name, self::HOOK_PREFIX ) ) {
                return false;
            }
        }
        return array() !== self::hooks();
    }
}
