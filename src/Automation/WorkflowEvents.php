<?php
namespace HVACB\Automation;

defined( 'ABSPATH' ) || exit;

/** Staff-visible audit records on a booking. Repeated events must not raise SQL errors. */
final class WorkflowEvents {
    public static function log( array $booking, string $type, string $title, string $message, string $key = '' ): void {
        $business_id = (int) ( $booking['business_id'] ?? 0 );
        $booking_id  = (int) ( $booking['id'] ?? 0 );
        if ( $business_id < 1 || $booking_id < 1 ) { return;
        }
        $dedupe = substr( 'wf:' . sanitize_key( $type ) . ':' . $booking_id . ':' . ( $key ?: 'once' ), 0, 191 );
        global $wpdb;
        $table = $wpdb->prefix . 'hvacb_booking_activity';
        // Unique (business_id, dedupe_key) is the concurrency-safe guard.
        // Repeated CRM syncs are expected to reuse the same activity key.
        // This affects only internal booking history, never sends customer messages.
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$table}
              (business_id, dedupe_key, event_type, booking_id, title, message, created_at)
              VALUES (%d, %s, %s, %d, %s, %s, %s)",
            $business_id,
            $dedupe,
            'booking_' . sanitize_key( $type ),
            $booking_id,
            sanitize_text_field( $title ),
            sanitize_textarea_field( $message ),
            current_time( 'mysql', true )
        ) );
    }
}
