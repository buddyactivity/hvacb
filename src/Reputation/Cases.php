<?php
namespace HVACB\Reputation;

use HVACB\Admin\Bookings\Scope;
use HVACB\Booking\BookingRepository;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/** One authoritative, booking-linked customer service case; no new CRM Deal or FluentCart order. */
final class Cases {
    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'hvacb_reputation_cases';
    }


    private static function audit( int $case_id, string $type, int $actor = 0 ): void {
        if ( ! $case_id ) { return;
        }
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'hvacb_reputation_case_history',
            array(
                'business_id' => (int) BusinessContext::business_id(),
                'case_id' => $case_id,
                'event_type' => $type,
                'actor_user_id' => $actor,
                'created_at' => current_time( 'mysql', true ),
            ),
            array( '%d', '%d', '%s', '%d', '%s' )
        );
    }

    public static function history( int $case_id ): array {
        $case = self::find( $case_id );
        if ( ! $case || ! self::can_manage( $case ) ) { return array();
        }
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            'SELECT event_type, actor_user_id, created_at FROM ' . $wpdb->prefix .
            'hvacb_reputation_case_history WHERE business_id = %d AND case_id = %d ORDER BY id ASC LIMIT 100',
            (int) BusinessContext::business_id(), $case_id
        ), ARRAY_A ) ?: array();
    }

    public static function for_booking( int $booking_id ): ?array {
        global $wpdb;
        $business = (int) BusinessContext::business_id();
        if ( ! $business || ! $booking_id ) { return null;
        }
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE business_id = %d AND booking_id = %d LIMIT 1',
            $business, $booking_id
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    public static function find( int $id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE id = %d AND business_id = %d LIMIT 1',
            $id, (int) BusinessContext::business_id()
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    /** No unauthorized staff can discover or change other staff's service cases. */
    public static function can_manage( array $case ): bool {
        if ( ! current_user_can( 'hvacb_manage_bookings' ) ) { return false;
        }
        $booking = ( new BookingRepository() )->find( (int) $case['booking_id'] );
        return is_array( $booking )
            && (int) $booking['business_id'] === (int) BusinessContext::business_id()
            && Scope::can_see( $booking );
    }

    public static function submit( array $booking, array $keys, string $note, bool $contact_requested, ?array $context = null ) {
        $bid = (int) BusinessContext::business_id();
        $booking_id = (int) ( $booking['id'] ?? 0 );
        if ( ! $bid || ! $booking_id || (int) ( $booking['business_id'] ?? 0 ) !== $bid ) { return false;
        }
        $existing = self::for_booking( $booking_id );
        if ( $existing ) { return (int) $existing['id'];
        }
        $context = $context ?: ServiceContext::resolve( $booking, 'default' );
        $valid = ChoiceLibrary::selected( $booking, $keys, $context );
        // Save what the customer explicitly chose, not just issue-valued answers.
        $issue_keys = array_map( static function ( $c ) { return $c['id']; }, $valid );
        $issue_labels = array_map( static function ( $c ) { return $c['label']; }, $valid );
        // Someone may request a callback without completing any Review Assistant questions.
        if ( ! $issue_keys ) { $issue_keys = array( 'general_help' ); $issue_labels = array( __( 'Customer requested assistance', 'hvacb' ) ); }
        $now = current_time( 'mysql', true );
        global $wpdb;
        $assigned = 0;
        if ( ! empty( $booking['staff_id'] ) ) {
            $assigned = (int) $wpdb->get_var( $wpdb->prepare(
                'SELECT wordpress_user_id FROM ' . $wpdb->prefix . 'hvacb_staff WHERE id = %d AND business_id = %d AND status = %s',
                (int) $booking['staff_id'], $bid, 'active'
            ) );
        }
        $saved = $wpdb->insert(
            self::table(),
            array(
                'business_id' => $bid, 'booking_id' => $booking_id,
                'issue_keys' => wp_json_encode( $issue_keys ), 'issue_labels_json' => wp_json_encode( $issue_labels ),
                'reported_service' => (string) $context['label'], 'service_origin' => (string) $context['origin'],
                'note' => sanitize_textarea_field( substr( $note, 0, 1500 ) ),
                'contact_requested' => $contact_requested ? 1 : 0,
                'status' => 'open', 'assigned_user_id' => $assigned,
                'opened_at' => $now, 'updated_at' => $now,
            ),
            array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s' )
        );
        if ( false === $saved ) {
            // Unique booking key turns concurrent double submissions into one case.
            $existing = self::for_booking( $booking_id );
            return $existing ? (int) $existing['id'] : false;
        }
        self::audit( (int) $wpdb->insert_id, 'opened' );
        Events::record( $booking, 'case_opened' );
        try {
            \HVACB\Notifications\NotificationJournal::publish_booking(
                'case.opened', $booking, 'case:' . (int) $wpdb->insert_id
            );
        } catch ( \Throwable $ignored ) {
            // The case row is already committed and is the record that matters. A journal
            // failure (Notifications disabled, or a schema difference) must not lose the
            // case or report failure to the customer who asked for help. The journal is
            // idempotent per subject key, so a later publish re-sends this event.
        }
        do_action( 'hvacb_reputation_case_opened', (int) $wpdb->insert_id, $booking_id );
        return (int) $wpdb->insert_id;
    }

    public static function update_status( int $id, string $next ): bool {
        $case = self::find( $id );
        if ( ! $case || ! self::can_manage( $case ) ) { return false;
        }
        $allowed = array(
            'open' => array( 'in_progress', 'resolved' ),
            'in_progress' => array( 'resolved', 'open' ),
            'resolved' => array( 'reopened' ),
            'reopened' => array( 'in_progress', 'resolved' ),
        );
        if ( ! in_array( $next, $allowed[ (string) $case['status'] ] ?? array(), true ) ) { return false;
        }
        global $wpdb;
        $now = current_time( 'mysql', true );
        $changed = $wpdb->update(
            self::table(),
            array( 'status' => $next, 'updated_at' => $now, 'resolved_at' => 'resolved' === $next ? $now : null ),
            array( 'id' => $id, 'business_id' => (int) BusinessContext::business_id(), 'status' => (string) $case['status'] ),
            array( '%s', '%s', '%s' ),
            array( '%d', '%d', '%s' )
        );
        if ( 1 !== (int) $changed ) { return false;
        }
        self::audit( $id, $next, get_current_user_id() );
        if ( 'resolved' === $next ) {
            $booking = ( new BookingRepository() )->find( (int) $case['booking_id'] );
            if ( $booking ) {
                try {
                    \HVACB\Notifications\NotificationJournal::publish_booking(
                        'case.resolved', $booking, 'case:' . $id . ':resolved:' . $now
                    );
                } catch ( \Throwable $ignored ) {
                    // As above: the status change is already stored. Telling the customer is
                    // best-effort and keyed on 'case:<id>:resolved:<time>', so it can be
                    // re-published without duplicating the notice.
                }
            }
        }
        return true;
    }

    public static function listing( int $limit = 50, bool $staff_scoped = true ): array {
        global $wpdb;
        $bid = (int) BusinessContext::business_id();
        if ( ! $bid ) { return array();
        }
        $limit = max( 1, min( 100, $limit ) );
        $where = $wpdb->prepare( ' c.business_id = %d', $bid );
        if ( $staff_scoped ) {
            $scope = Scope::staff_id();
            if ( PHP_INT_MAX === $scope ) { return array();
            }
            if ( $scope ) { $where .= $wpdb->prepare( ' AND b.staff_id = %d', $scope );
            }
        }
        $sql = "SELECT c.*, b.booking_id AS booking_reference, b.customer_name, b.staff_id
                FROM " . self::table() . " c
                INNER JOIN {$wpdb->prefix}hvacb_bookings b ON b.id = c.booking_id AND b.business_id = c.business_id
                WHERE {$where} ORDER BY CASE WHEN c.status = 'resolved' THEN 1 ELSE 0 END, c.updated_at DESC LIMIT {$limit}";
        return $wpdb->get_results( $sql, ARRAY_A ) ?: array();
    }

    public static function summary(): array {
        global $wpdb;
        $bid = (int) BusinessContext::business_id();
        if ( ! $bid ) { return array( 'open' => 0, 'resolved' => 0 );
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT status, COUNT(*) AS total FROM ' . self::table() . ' WHERE business_id = %d GROUP BY status', $bid
        ), ARRAY_A ) ?: array();
        $out = array( 'open' => 0, 'resolved' => 0 );
        foreach ( $rows as $row ) {
            if ( 'resolved' === $row['status'] ) { $out['resolved'] += (int) $row['total'];
            } else { $out['open'] += (int) $row['total'];
            }
        }
        return $out;
    }

    public static function issue_labels( array $case ): array {
        $labels = json_decode( (string) ( $case['issue_labels_json'] ?? '[]' ), true );
        return is_array( $labels ) ? array_map( 'sanitize_text_field', $labels ) : array();
    }
}
