<?php
/**
 * When a service reminder may be sent, and when it must not be.
 *
 * Pure: no WordPress, no database, no email, so every rule below is unit tested.
 * ServiceReturn already works out each service's due date and whether a later
 * visit, a future booking or a per-booking switch has settled the matter. This
 * class only decides whether today is the day to write to the customer.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class ServiceDueRules {

    /** Days before the due date that the reminder goes out. */
    const DEFAULT_LEAD = 7;
    const MIN_LEAD     = 0;
    const MAX_LEAD     = 30;

    /**
     * How far past the due date a reminder may still be sent.
     *
     * This is the safeguard that stops the first run from emailing every
     * customer whose service went overdue months ago. Without it, switching the
     * feature on would send a backlog in one go.
     */
    const MAX_OVERDUE = 30;

    /** @param mixed $value */
    public static function lead_days( $value ): int {
        $days = (int) $value;
        if ( $days < self::MIN_LEAD ) {
            return self::MIN_LEAD;
        }
        return $days > self::MAX_LEAD ? self::MAX_LEAD : $days;
    }

    /**
     * The stored settings, normalised. Off by default: a new email must never
     * start writing to customers because the plugin was updated.
     *
     * @param mixed $raw
     * @return array{enabled:bool,lead_days:int}
     */
    public static function settings( $raw ): array {
        $raw = is_array( $raw ) ? $raw : array();
        return array(
            'enabled'   => ! empty( $raw['enabled'] ),
            'lead_days' => self::lead_days( $raw['lead_days'] ?? self::DEFAULT_LEAD ),
        );
    }

    private static function is_date( string $value ): bool {
        return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value );
    }

    /** Whole days from $from to $to. Negative when $to is in the past. */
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
     * Should this service on this booking get a reminder today?
     *
     * @param array  $row   One row from ServiceReturn::rows().
     * @param string $today Y-m-d in the business's own timezone.
     * @param int    $lead  Days before the due date to send.
     * @return array{send:bool,reason:string,days:?int}
     */
    public static function decide( array $row, string $today, int $lead ): array {
        $no = static function ( string $reason, ?int $days = null ): array {
            return array( 'send' => false, 'reason' => $reason, 'days' => $days );
        };
        $state = (string) ( $row['state'] ?? '' );
        if ( 'later' === $state ) {
            return $no( 'a_later_visit_restarted_this_cycle' );
        }
        if ( 'booked' === $state ) {
            return $no( 'already_booked_again' );
        }
        if ( 'off' === $state || 'off' === (string) ( $row['override'] ?? '' ) ) {
            return $no( 'reminder_turned_off_for_this_booking' );
        }
        if ( (int) ( $row['days'] ?? 0 ) < 1 ) {
            return $no( 'this_service_has_no_return_interval' );
        }
        $due = (string) ( $row['due'] ?? '' );
        if ( ! self::is_date( $due ) || ! self::is_date( $today ) ) {
            return $no( 'no_usable_due_date' );
        }
        $days = self::days_between( $today, $due );
        if ( null === $days ) {
            return $no( 'no_usable_due_date' );
        }
        if ( $days > self::lead_days( $lead ) ) {
            return $no( 'not_due_yet', $days );
        }
        if ( $days < -self::MAX_OVERDUE ) {
            return $no( 'overdue_for_too_long_to_write_now', $days );
        }
        return array( 'send' => true, 'reason' => 'due', 'days' => $days );
    }

    /** The parts that make one reminder unique: this booking, this service, this due date. */
    public static function dedupe_parts( int $booking_id, array $row ): array {
        return array( $booking_id, (int) ( $row['product_id'] ?? 0 ), (string) ( $row['due'] ?? '' ) );
    }

    /**
     * Synthetic checks only.
     *
     * @return array{success:bool,passed_checks:int,failed_checks:string[],checks:array<string,bool>}
     */
    public static function smoke(): array {
        $today = '2027-01-10';
        $row   = static function ( array $change = array() ): array {
            return array_merge(
                array( 'product_id' => 19, 'days' => 180, 'due' => '2027-01-14', 'state' => 'upcoming', 'override' => '' ),
                $change
            );
        };
        $reason = static function ( array $change, int $lead = 7 ) use ( $row, $today ): string {
            return (string) self::decide( $row( $change ), $today, $lead )['reason'];
        };
        $checks = array(
            'sends_four_days_before_due'      => true === self::decide( $row(), $today, 7 )['send'],
            'does_not_send_too_early'         => 'not_due_yet' === $reason( array( 'due' => '2027-03-01' ) ),
            'sends_on_the_due_day'            => true === self::decide( $row( array( 'due' => $today, 'state' => 'due' ) ), $today, 7 )['send'],
            'sends_when_recently_overdue'     => true === self::decide( $row( array( 'due' => '2027-01-01', 'state' => 'overdue' ) ), $today, 7 )['send'],
            'refuses_a_long_overdue_backlog'  => 'overdue_for_too_long_to_write_now' === $reason( array( 'due' => '2026-06-01', 'state' => 'overdue' ) ),
            'skips_a_later_visit'             => 'a_later_visit_restarted_this_cycle' === $reason( array( 'state' => 'later' ) ),
            'skips_when_already_booked'       => 'already_booked_again' === $reason( array( 'state' => 'booked' ) ),
            'skips_when_switched_off'         => 'reminder_turned_off_for_this_booking' === $reason( array( 'state' => 'off' ) ),
            'skips_an_override_set_to_off'    => 'reminder_turned_off_for_this_booking' === $reason( array( 'override' => 'off' ) ),
            'skips_a_service_with_no_cycle'   => 'this_service_has_no_return_interval' === $reason( array( 'days' => 0 ) ),
            'skips_a_broken_due_date'         => 'no_usable_due_date' === $reason( array( 'due' => 'soon' ) ),
            'a_zero_lead_sends_only_when_due' => 'not_due_yet' === $reason( array(), 0 )
                && true === self::decide( $row( array( 'due' => $today ) ), $today, 0 )['send'],
            'lead_is_clamped'                 => 0 === self::lead_days( -5 ) && 30 === self::lead_days( 99 ) && 7 === self::lead_days( 7 ),
            'settings_are_off_by_default'     => false === self::settings( array() )['enabled']
                && self::DEFAULT_LEAD === self::settings( array() )['lead_days'],
            'settings_normalise'              => true === self::settings( array( 'enabled' => 1, 'lead_days' => '400' ) )['enabled']
                && 30 === self::settings( array( 'enabled' => 1, 'lead_days' => '400' ) )['lead_days'],
            'days_between_counts_both_ways'   => 4 === self::days_between( $today, '2027-01-14' )
                && -9 === self::days_between( $today, '2027-01-01' )
                && null === self::days_between( $today, 'nope' ),
            'dedupe_parts_identify_the_send'  => array( 412, 19, '2027-01-14' ) === self::dedupe_parts( 412, $row() ),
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
