<?php
/**
 * When a review follow-up may be sent. Pure decisions, no database, no mail.
 *
 * The review invitation itself already goes out: Reputation\Feedback appends a
 * signed "Share your experience" link to the completed email. This is only the
 * one follow-up for customers who never opened that link, which the reputation
 * event log can prove, because Feedback records invite_shown on page load.
 *
 * Three safeguards, all tested at their exact edges:
 *   MAX_AGE    a job finished longer ago than this is never chased.
 *   lead_days  nobody is chased before the invitation has had time to work.
 *   daily_cap  a first run against a backlog drains instead of flooding.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class ReviewNudgeRules {

    const PROGRAM     = 'review_followup';
    const DEFAULT_LEAD = 5;
    const MIN_LEAD     = 2;
    const MAX_LEAD     = 21;

    /** A job finished more than this many days ago is left alone. */
    const MAX_AGE = 30;

    const DEFAULT_CAP = 10;
    const MAX_CAP     = 50;

    /**
     * @param mixed $raw The stored option, whatever shape it is in.
     * @return array{enabled:bool,lead_days:int,daily_cap:int}
     */
    public static function settings( $raw ): array {
        $raw  = is_array( $raw ) ? $raw : array();
        $lead = isset( $raw['lead_days'] ) ? (int) $raw['lead_days'] : self::DEFAULT_LEAD;
        $cap  = isset( $raw['daily_cap'] ) ? (int) $raw['daily_cap'] : self::DEFAULT_CAP;
        return array(
            'enabled'   => ! empty( $raw['enabled'] ),
            'lead_days' => self::lead_days( $lead ),
            'daily_cap' => max( 1, min( self::MAX_CAP, $cap ) ),
        );
    }

    public static function lead_days( int $lead ): int {
        return max( self::MIN_LEAD, min( self::MAX_LEAD, $lead ) );
    }

    /**
     * A real calendar date. The regex alone is not enough: MySQL hands back
     * '0000-00-00' for a zero date, which matches the shape but is not a day,
     * and strtotime() turns it into a real timestamp rather than failing.
     */
    private static function is_date( string $value ): bool {
        if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m ) ) {
            return false;
        }
        return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
    }

    /** Whole days from $from to $to, or null when either date is unusable. */
    public static function days_between( string $from, string $to ): ?int {
        if ( ! self::is_date( $from ) || ! self::is_date( $to ) ) {
            return null;
        }
        $a = strtotime( $from . ' UTC' );
        $b = strtotime( $to . ' UTC' );
        if ( false === $a || false === $b ) {
            return null;
        }
        return (int) round( ( $b - $a ) / 86400 );
    }

    /**
     * @param array<string,mixed> $row   completed_on (Y-m-d) and engaged (bool).
     * @param string              $today Y-m-d in the site's timezone.
     * @param int                 $lead  Days to wait after completion.
     * @return array{send:bool,reason:string,age:?int}
     */
    public static function decide( array $row, string $today, int $lead ): array {
        $no = static function ( string $reason, ?int $age = null ): array {
            return array(
                'send'   => false,
                'reason' => $reason,
                'age'    => $age,
            );
        };

        $completed = trim( (string) ( $row['completed_on'] ?? '' ) );
        if ( '' === $completed ) {
            return $no( 'no_completion_date' );
        }
        $age = self::days_between( $completed, $today );
        if ( null === $age ) {
            return $no( 'broken_completion_date' );
        }
        // Somebody who opened the invitation has already answered it, either way.
        if ( ! empty( $row['engaged'] ) ) {
            return $no( 'customer_already_opened_the_invitation', $age );
        }
        if ( $age < 0 ) {
            return $no( 'completion_date_is_in_the_future', $age );
        }
        $lead = self::lead_days( $lead );
        if ( $age < $lead ) {
            return $no( 'not_due_yet', $age );
        }
        if ( $age > self::MAX_AGE ) {
            return $no( 'finished_too_long_ago', $age );
        }
        return array(
            'send'   => true,
            'reason' => 'eligible',
            'age'    => $age,
        );
    }

    /** One follow-up per booking, ever. */
    public static function dedupe_parts( int $booking_id ): array {
        return array( 'b', (string) $booking_id );
    }

    public static function smoke(): array {
        $today = '2026-12-01';
        $on    = static function ( string $completed, bool $engaged = false ): array {
            return array(
                'completed_on' => $completed,
                'engaged'      => $engaged,
            );
        };
        $checks = array(
            'sends_after_the_lead'           => true === self::decide( $on( '2026-11-25' ), $today, 5 )['send'],
            'sends_on_the_lead_day'          => true === self::decide( $on( '2026-11-26' ), $today, 5 )['send'],
            'waits_one_day_short'            => 'not_due_yet' === self::decide( $on( '2026-11-27' ), $today, 5 )['reason'],
            'sends_at_the_age_limit'         => true === self::decide( $on( '2026-11-01' ), $today, 5 )['send'],
            'refuses_one_day_past_the_limit' => 'finished_too_long_ago' === self::decide( $on( '2026-10-31' ), $today, 5 )['reason'],
            'skips_a_customer_who_opened_it' => 'customer_already_opened_the_invitation' === self::decide( $on( '2026-11-25', true ), $today, 5 )['reason'],
            'refuses_a_future_date'          => 'completion_date_is_in_the_future' === self::decide( $on( '2026-12-05' ), $today, 5 )['reason'],
            'refuses_no_date'                => 'no_completion_date' === self::decide( $on( '' ), $today, 5 )['reason'],
            'refuses_a_broken_date'          => 'broken_completion_date' === self::decide( $on( 'not-a-date' ), $today, 5 )['reason'],
            'refuses_a_mysql_zero_date'      => 'broken_completion_date' === self::decide( $on( '0000-00-00' ), $today, 5 )['reason'],
            'refuses_an_impossible_day'      => 'broken_completion_date' === self::decide( $on( '2026-02-30' ), $today, 5 )['reason'],
            'a_long_lead_still_sends'        => true === self::decide( $on( '2026-11-10' ), $today, 21 )['send'],
            'lead_is_clamped_low'            => self::MIN_LEAD === self::lead_days( 0 ),
            'lead_is_clamped_high'           => self::MAX_LEAD === self::lead_days( 999 ),
            'settings_are_off_by_default'    => false === self::settings( array() )['enabled'],
            'settings_default_the_lead'      => self::DEFAULT_LEAD === self::settings( array() )['lead_days'],
            'settings_default_the_cap'       => self::DEFAULT_CAP === self::settings( array() )['daily_cap'],
            'settings_clamp_the_cap'         => self::MAX_CAP === self::settings( array( 'daily_cap' => 9999 ) )['daily_cap'],
            'a_zero_cap_is_raised_to_one'    => 1 === self::settings( array( 'daily_cap' => 0 ) )['daily_cap'],
            'settings_survive_rubbish'       => false === self::settings( 'nonsense' )['enabled'],
            'age_is_reported'                => 6 === self::decide( $on( '2026-11-25' ), $today, 5 )['age'],
            'dedupe_is_one_per_booking'      => array( 'b', '41' ) === self::dedupe_parts( 41 ),
        );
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
}
