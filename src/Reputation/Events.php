<?php
namespace HVACB\Reputation;

use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/** First-party interaction telemetry, never a claim of Google review publication. */
final class Events {
    const TYPES = array( 'assistant_opened', 'google_opened', 'draft_copied', 'case_opened', 'invite_shown' );

    public static function record( array $booking, string $type ): bool {
        if ( ! in_array( $type, self::TYPES, true ) ) { return false;
        }
        $bid = (int) BusinessContext::business_id();
        if ( $bid < 1 || (int) ( $booking['business_id'] ?? 0 ) !== $bid ) { return false;
        }
        global $wpdb;
        $sql = $wpdb->prepare(
            'INSERT IGNORE INTO ' . $wpdb->prefix . 'hvacb_reputation_events (business_id,booking_id,event_type,created_at) VALUES (%d,%d,%s,%s)',
            $bid, (int) $booking['id'], $type, current_time( 'mysql', true )
        );
        return false !== $wpdb->query( $sql );
    }

    public static function summary(): array {
        global $wpdb;
        $bid = (int) BusinessContext::business_id();
        $out = array_fill_keys( self::TYPES, 0 );
        if ( ! $bid ) { return $out;
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT event_type, COUNT(*) AS n FROM ' . $wpdb->prefix . 'hvacb_reputation_events WHERE business_id = %d GROUP BY event_type', $bid
        ), ARRAY_A ) ?: array();
        foreach ( $rows as $row ) {
            if ( isset( $out[ $row['event_type'] ] ) ) { $out[ $row['event_type'] ] = (int) $row['n'];
            }
        }
        return $out;
    }
}
