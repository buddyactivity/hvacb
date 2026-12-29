<?php
/**
 * The engagement send ledger: one row per signal, so nothing is ever sent twice.
 *
 * It reuses the existing booking activity table, whose UNIQUE KEY on
 * (business_id, dedupe_key) makes a claim atomic: two cron runs racing for the
 * same customer cannot both win, because the second INSERT fails. No new table
 * and no schema change.
 *
 * Fail-closed on purpose: if the ledger cannot record a claim, the caller must
 * not send. A missed reminder is recoverable; a duplicate one is not.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

final class EngagementLedger {

    /** Every row this class writes carries this event type. */
    const EVENT = 'engagement_signal';

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'hvacb_booking_activity';
    }

    /** True when this exact signal has already been recorded. */
    public static function sent( string $key ): bool {
        if ( '' === $key ) {
            return false;
        }
        global $wpdb;
        $table = self::table();
        $found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE business_id = %d AND dedupe_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
                (int) BusinessContext::business_id(),
                $key
            )
        );
        return (int) $found > 0;
    }

    /**
     * Take the key, or lose the race. The unique index decides, never a read.
     *
     * @param string $key        The ledger key from EngagementTriggers::dedupe_key().
     * @param string $program    Program key, recorded for the owner's audit trail.
     * @param string $title      One short owner-facing line. Falls back to the program key.
     * @param int    $booking_id The booking this signal belongs to, or 0 when it belongs to none.
     *                           A real id makes the row show in that booking's history.
     * @return bool True only when this call is the one that claimed the key.
     */
    public static function claim( string $key, string $program, string $title = '', int $booking_id = 0 ): bool {
        if ( '' === $key || '' === $program ) {
            return false;
        }
        global $wpdb;
        // A duplicate key is an expected outcome here, not a fault, so it must
        // not reach the debug log or an admin notice.
        $previous = $wpdb->suppress_errors( true );
        $written  = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            self::table(),
            array(
                'business_id' => (int) BusinessContext::business_id(),
                'dedupe_key'  => $key,
                'booking_id'  => max( 0, $booking_id ),
                'event_type'  => self::EVENT,
                'title'       => '' !== $title ? $title : $program,
                'message'     => '',
                'created_at'  => current_time( 'mysql', true ),
            ),
            array( '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
        );
        $wpdb->suppress_errors( $previous );
        return false !== $written;
    }

    /**
     * How many signals one program has recorded since a UTC datetime.
     * Read-only, for the owner's screens and QA.
     *
     * @param string $program  Program key.
     * @param string $since_at 'Y-m-d H:i:s' in UTC.
     */
    public static function count_since( string $program, string $since_at ): int {
        $prefix = EngagementTriggers::dedupe_key( $program );
        if ( '' === $prefix || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $since_at ) ) {
            return 0;
        }
        global $wpdb;
        $table = self::table();
        $count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE business_id = %d AND event_type = %s AND dedupe_key LIKE %s AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
                (int) BusinessContext::business_id(),
                self::EVENT,
                $wpdb->esc_like( $prefix . ':' ) . '%',
                $since_at
            )
        );
        return (int) $count;
    }
}
