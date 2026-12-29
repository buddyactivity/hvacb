<?php
/**
 * When each customer-lifecycle email is due, as pure rules.
 *
 * Four cards use these: Welcome, thank-you after the first booking, the
 * second-booking nudge and the anniversary of the first booking. Two one-off
 * cards (new service, occasions) use the date the owner picked. Nothing here
 * touches WordPress, the database, MailerPress or email, so every rule is
 * unit tested on a plain PHP binary.
 *
 * A rule answers one question: is this customer due this email today? It
 * returns the parts that make that signal unique (used for the send ledger),
 * or an empty array when the customer is not due. The caller still applies
 * EngagementTriggers::decide() (consent, open complaint, approval) before
 * anything is sent.
 *
 * Every window is a range, not a single day, so a scan that was missed for a
 * day or two still reaches the customer, and the ledger stops a second send.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class LifecycleRules {

    /** Program keys this class decides for. */
    const PROGRAMS = array( 'welcome', 'first_thanks', 'second_nudge', 'anniversary', 'service_announcement', 'occasions' );

    /** The two cards the owner times by picking a date. */
    const ONE_OFF = array( 'service_announcement', 'occasions' );

    /** A one-off sends on its date, and for two days after in case a daily run was missed. */
    const ONE_OFF_WINDOW_DAYS = 2;

    /** Welcome: only contacts that joined in the last few days, never the existing list. */
    const WELCOME_MAX_DAYS = 7;

    /** Thank-you: from the day after the visit, for a week. */
    const THANKS_FROM_DAYS = 1;
    const THANKS_TO_DAYS   = 7;

    /** Second-booking nudge: a month after the visit, for a month. */
    const NUDGE_FROM_DAYS = 30;
    const NUDGE_TO_DAYS   = 60;

    /** Anniversary: the day itself and the following week. */
    const ANNIVERSARY_WINDOW_DAYS = 7;

    /** Whole days from $from to $to (both Y-m-d), or null when either is not a date. */
    public static function days_between( string $from, string $to ): ?int {
        $a = self::ts( $from );
        $b = self::ts( $to );
        return ( null === $a || null === $b ) ? null : (int) floor( ( $b - $a ) / 86400 );
    }

    /**
     * Is this customer due this program's email today?
     *
     * @param string $program Program key from self::PROGRAMS.
     * @param array  $facts {
     *     @type string $today              Y-m-d, in the business's timezone.
     *     @type string $joined_on          Y-m-d the contact was created in MailerPress.
     *     @type int    $total_bookings     Completed bookings.
     *     @type string $first_booking_date Y-m-d of the first booking.
     *     @type string $last_visit_date    Y-m-d of the last completed visit.
     *     @type bool   $has_upcoming       The customer already has a future booking.
     *     @type string $send_on            Y-m-d the owner picked for a one-off card.
     *     @type string $occasion_id        Which occasion, for the seasonal card.
     * }
     * @param string $contact_key Stable id for this customer, never an email address.
     * @return string[] Signal parts for the ledger key, or array() when not due.
     */
    public static function signal( string $program, array $facts, string $contact_key ): array {
        $today = (string) ( $facts['today'] ?? '' );
        $total = (int) ( $facts['total_bookings'] ?? 0 );
        if ( '' === $contact_key || null === self::ts( $today ) ) {
            return array();
        }
        switch ( $program ) {
            case 'welcome':
                $age = self::days_between( (string) ( $facts['joined_on'] ?? '' ), $today );
                return ( null !== $age && $age >= 0 && $age <= self::WELCOME_MAX_DAYS ) ? array( $contact_key ) : array();

            case 'first_thanks':
                $since = self::days_between( (string) ( $facts['last_visit_date'] ?? '' ), $today );
                return ( 1 === $total && null !== $since && $since >= self::THANKS_FROM_DAYS && $since <= self::THANKS_TO_DAYS )
                    ? array( $contact_key ) : array();

            case 'second_nudge':
                $since = self::days_between( (string) ( $facts['last_visit_date'] ?? '' ), $today );
                return ( 1 === $total && empty( $facts['has_upcoming'] ) && null !== $since
                    && $since >= self::NUDGE_FROM_DAYS && $since <= self::NUDGE_TO_DAYS )
                    ? array( $contact_key ) : array();

            case 'service_announcement':
            case 'occasions':
                $on    = (string) ( $facts['send_on'] ?? '' );
                $since = self::days_between( $on, $today );
                if ( null === $since || $since < 0 || $since > self::ONE_OFF_WINDOW_DAYS ) {
                    return array();
                }
                // Each occasion is its own message, so a customer can get New Year and Christmas.
                $occasion = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $facts['occasion_id'] ?? '' ) ) );
                return '' !== $occasion ? array( $contact_key, $on, 'o' . $occasion ) : array( $contact_key, $on );

            case 'anniversary':
                $years = self::anniversary_years( (string) ( $facts['first_booking_date'] ?? '' ), $today );
                return $years >= 1 ? array( $contact_key, 'y' . $years ) : array();
        }
        return array();
    }

    /**
     * Which anniversary of the first booking is running today, or 0.
     * A 29 February first booking is marked on 28 February in other years.
     */
    public static function anniversary_years( string $first, string $today ): int {
        $f = self::ts( $first );
        $t = self::ts( $today );
        if ( null === $f || null === $t || $f >= $t ) {
            return 0;
        }
        $month = (int) gmdate( 'n', $f );
        $day   = (int) gmdate( 'j', $f );
        $year  = (int) gmdate( 'Y', $t );
        for ( $y = $year; $y >= $year - 1; $y-- ) {
            $d = ( 2 === $month && 29 === $day && ! checkdate( 2, 29, $y ) ) ? 28 : $day;
            $mark = self::ts( sprintf( '%04d-%02d-%02d', $y, $month, $d ) );
            if ( null === $mark ) {
                continue;
            }
            $gap = (int) floor( ( $t - $mark ) / 86400 );
            $n   = $y - (int) gmdate( 'Y', $f );
            if ( $gap >= 0 && $gap <= self::ANNIVERSARY_WINDOW_DAYS && $n >= 1 ) {
                return $n;
            }
        }
        return 0;
    }

    private static function ts( string $date ): ?int {
        if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
            return null;
        }
        return gmmktime( 0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1] );
    }
}
