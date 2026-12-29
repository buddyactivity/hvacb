<?php
namespace HVACB\Growth;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Persistence for loyalty events (one row per award, unique event key).
 */
class GrowthEventRepository {
    private $table;

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'hvacb_growth_events';
    }

    public function create( array $event ) {
        global $wpdb;
        $defaults = array(
            'business_id' => 1,
            'event_key' => '',
            'event_type' => '',
            'customer_id' => null,
            'source_id' => null,
            'wp_user_id' => null,
            'rule_id' => null,
            'status' => 'pending_user',
            'points' => 0,
            'point_type' => 'mycred_default',
            'data' => null,
            'created_at' => current_time( 'mysql', true ),
            'processed_at' => null,
            'updated_at' => current_time( 'mysql', true ),
        );
        $row = array_merge( $defaults, $event );
        $formats = array(
            '%d','%s','%s','%d','%d','%d','%s','%s','%d','%s','%s','%s','%s','%s'
        );
        $inserted = $wpdb->insert( $this->table, $row, $formats );
        if ( false !== $inserted ) { return (int) $wpdb->insert_id;
        }
        return 0;
    }

    public function find_by_key( $event_key ) {
        global $wpdb;
        $event_key = sanitize_text_field( $event_key );
        if ( '' === $event_key ) { return null;
        }
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE event_key = %s LIMIT 1", $event_key ), ARRAY_A );
    }

    public function update( $id, array $data ) {
        global $wpdb;
        $id = absint( $id );
        if ( ! $id ) { return false;
        }
        $data['updated_at'] = current_time( 'mysql', true );
        $formats = array();
        foreach ( $data as $value ) {
            if ( is_int( $value ) ) { $formats[] = '%d';
            } elseif ( is_float( $value ) ) { $formats[] = '%f';
            } else { $formats[] = '%s';
            }
        }
        return false !== $wpdb->update( $this->table, $data, array( 'id' => $id ), $formats, array( '%d' ) );
    }

    /** Waiting events follow the customer when duplicate contacts are merged by a confirmed email. */
    public function move_pending( array $from_contact_ids, $to_contact_id ) {
        global $wpdb;
        $from = array_values( array_filter( array_map( 'absint', $from_contact_ids ) ) );
        $to   = absint( $to_contact_id );
        if ( ! $from || ! $to ) { return 0;
        }
        $in = implode( ',', array_fill( 0, count( $from ), '%d' ) );
        return (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table} SET customer_id = %d, updated_at = %s WHERE customer_id IN ($in) AND customer_id <> %d AND status IN ('pending_user','pending_reward','ready')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            array_merge( array( $to, current_time( 'mysql', true ) ), $from, array( $to ) )
        ) );
    }

    public function pending_for_contact( $contact_id ) {
        global $wpdb;
        $contact_id = absint( $contact_id );
        if ( ! $contact_id ) { return array();
        }
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->table} WHERE customer_id = %d AND status IN ('pending_user','pending_reward','ready') ORDER BY id ASC",
                $contact_id
            ),
            ARRAY_A
        );
        return is_array( $rows ) ? $rows : array();
    }
}
