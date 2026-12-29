<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || exit;

/** Scheduled-visit slots of an entitlement. A slot is schedule only; it never changes the balance. */
final class VisitStore {
	const OPEN = array( 'upcoming', 'due', 'missed' );

	private static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_' . $name;
	}

	public static function create_many( int $entitlement_id, array $slots, array $v, string $today ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		foreach ( $slots as $s ) {
			$status = VisitRules::status_for( array( 'status' => 'upcoming' ) + $s, $v, $today );
			$wpdb->query( $wpdb->prepare(
				'INSERT IGNORE INTO ' . self::t( 'entitlement_visits' ) . ' (entitlement_id, seq, due_on, window_ends_on, status, created_at, updated_at) VALUES (%d, %d, %s, %s, %s, %s, %s)',
				$entitlement_id, (int) $s['seq'], $s['due_on'], $s['window_ends_on'], $status, $now, $now
			) );
		}
	}

	public static function for_entitlement( int $id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'entitlement_visits' ) . ' WHERE entitlement_id = %d ORDER BY seq', $id ), ARRAY_A ) ?: array();
	}

	public static function find( int $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'entitlement_visits' ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( self::t( 'entitlement_visits' ), $data + array( 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) );
	}

	/** Open slots, oldest due first, for the daily job and the Visits due screen. */
	public static function open( int $limit = 500, string $before = '' ): array {
		global $wpdb;
		$sql = 'SELECT * FROM ' . self::t( 'entitlement_visits' ) . " WHERE status IN ('upcoming','due','missed')";
		if ( '' !== $before ) {
			$sql .= $wpdb->prepare( ' AND due_on <= %s', $before );
		}
		return $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY due_on ASC, id ASC LIMIT %d', $limit ), ARRAY_A ) ?: array();
	}

	public static function open_for( int $entitlement_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'entitlement_visits' ) . " WHERE entitlement_id = %d AND status IN ('upcoming','due','missed') ORDER BY due_on ASC, id ASC", $entitlement_id ), ARRAY_A ) ?: array();
	}

	public static function for_booking( int $booking_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'entitlement_visits' ) . " WHERE booking_id = %d AND status = 'booked'", $booking_id ), ARRAY_A ) ?: array();
	}

	public static function delete_open( int $entitlement_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'entitlement_visits' ) . " WHERE entitlement_id = %d AND status IN ('upcoming','due','missed')", $entitlement_id ) );
	}

	public static function skip_open( int $entitlement_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'entitlement_visits' ) . " SET status = 'skipped', updated_at = %s WHERE entitlement_id = %d AND status IN ('upcoming','due','missed')", current_time( 'mysql', true ), $entitlement_id ) );
	}
}
