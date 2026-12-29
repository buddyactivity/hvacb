<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || exit;

/** Entitlements and their append-only ledger. Balance is always SUM(delta). */
final class EntitlementStore {

	private static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_' . $name;
	}

	private static function typed( ?array $r ) {
		if ( ! $r ) {
			return null;
		}
		foreach ( array( 'id', 'plan_id', 'wp_user_id', 'granted_units' ) as $k ) {
			$r[ $k ] = (int) ( $r[ $k ] ?? 0 );
		}
		$r['rules'] = json_decode( (string) ( $r['snapshot'] ?? '' ), true ) ?: array();
		return $r;
	}

	public static function find( $id ) {
		global $wpdb;
		return self::typed( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'entitlements' ) . ' WHERE id = %d', absint( $id ) ), ARRAY_A ) );
	}

	public static function balance( $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(delta),0) FROM ' . self::t( 'entitlement_ledger' ) . ' WHERE entitlement_id = %d', absint( $id ) ) );
	}

	/** id => balance in one query. */
	public static function balances( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		$out = array_fill_keys( $ids, 0 );
		if ( ! $ids ) {
			return $out;
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT entitlement_id, SUM(delta) s FROM ' . self::t( 'entitlement_ledger' ) . " WHERE entitlement_id IN ($in) GROUP BY entitlement_id", $ids ), ARRAY_A ) ?: array() as $r ) {
			$out[ (int) $r['entitlement_id'] ] = (int) $r['s'];
		}
		return $out;
	}

	/** Entitlements granted by a specific native subscription invoice key prefix. */
	public static function by_grant_prefix( string $prefix ): array {
		if ( '' === $prefix || strlen( $prefix ) > 100 ) { return array();
		}
		global $wpdb;
		$ledger = self::t( 'entitlement_ledger' );
		$entitlements = self::t( 'entitlements' );
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT e.id FROM {$entitlements} e INNER JOIN {$ledger} l ON l.entitlement_id = e.id
			 WHERE l.ledger_key LIKE %s ORDER BY e.id",
			$wpdb->esc_like( $prefix ) . '%'
		) ) ?: array();
		return array_values( array_filter( array_map( static function ( $id ) {
			return self::find( (int) $id );
		}, $ids ) ) );
	}

	/** Does this booking already have a granted service pack? Indexed lookup; no balance mutation. */
	public static function has_source_grant( int $booking_id ): bool {
		if ( $booking_id < 1 ) { return false;
		}
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . self::t( 'entitlements' ) . ' WHERE source_booking_id = %d LIMIT 1', $booking_id
		) );
	}

	/** Entitlements a booking bought. */
	public static function for_source( $booking_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'entitlements' ) . ' WHERE source_booking_id = %d', absint( $booking_id ) ), ARRAY_A ) ?: array();
		return array_values( array_filter( array_map( static function ( $r ) { return self::find( (int) $r['id'] ); }, $rows ) ) );
	}

	public static function has_use( $id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'entitlement_ledger' ) . " WHERE entitlement_id = %d AND reason = 'use'", absint( $id ) ) );
	}

	public static function ledger( $id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'entitlement_ledger' ) . ' WHERE entitlement_id = %d ORDER BY id DESC', absint( $id ) ), ARRAY_A ) ?: array();
	}

	/** One ledger row, once: the unique key makes a repeat do nothing. @return bool true when this call wrote it */
	public static function add( $entitlement_id, $delta, $reason, $key, $booking_id = null, $note = '', $actor = 0 ): bool {
		global $wpdb;
		$ok = $wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO ' . self::t( 'entitlement_ledger' ) . ' (entitlement_id, delta, reason, booking_id, note, actor_id, ledger_key, created_at) VALUES (%d, %d, %s, NULLIF(%s,\'\'), %s, %d, %s, %s)',
			absint( $entitlement_id ), (int) $delta, substr( $reason, 0, 12 ), null === $booking_id ? '' : (string) absint( $booking_id ), substr( (string) $note, 0, 255 ), absint( $actor ), $key, current_time( 'mysql', true )
		) );
		return 1 === (int) $ok;
	}

	public static function has_key( $key ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'entitlement_ledger' ) . ' WHERE ledger_key = %s', $key ) );
	}

	/** @return int new id */
	public static function create( array $row ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert( self::t( 'entitlements' ), $row + array( 'created_at' => $now, 'updated_at' => $now ) );
		$id = (int) $wpdb->insert_id;
		if ( $id ) {
			$wpdb->update( self::t( 'entitlements' ), array( 'code' => 'ENT-' . str_pad( (string) $id, 6, '0', STR_PAD_LEFT ) ), array( 'id' => $id ) );
		}
		return $id;
	}

	public static function update( $id, array $data ): void {
		global $wpdb;
		$wpdb->update( self::t( 'entitlements' ), $data + array( 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => absint( $id ) ) );
	}

	/** Email/portal identity first; phone-only lookup is reserved for staff when no email or account is known. */
	public static function for_customer( $email = '', $user_id = 0, $phone = '' ): array {
		global $wpdb;
		$where = array();
		$args  = array();
		if ( '' !== $email ) { $where[] = 'customer_email = %s'; $args[] = strtolower( $email ); }
		if ( $user_id ) { $where[] = 'wp_user_id = %d'; $args[] = (int) $user_id; }
		// A shared phone must not expose another email owner's entitlements.
		// Staff may still search by phone when no stronger identity is supplied.
		if ( ! $where && '' !== $phone ) { $where[] = 'customer_phone = %s'; $args[] = $phone; }
		if ( ! $where ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'entitlements' ) . ' WHERE (' . implode( ' OR ', $where ) . ') ORDER BY (expires_on IS NULL), expires_on ASC, id ASC', $args ), ARRAY_A ) ?: array();
		return array_map( array( __CLASS__, 'typed' ), $rows );
	}

	public static function search( $q, $limit = 100 ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( (string) $q ) . '%';
		$sql  = 'SELECT * FROM ' . self::t( 'entitlements' );
		$rows = '' === trim( (string) $q )
			? $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY id DESC LIMIT %d', $limit ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( $sql . ' WHERE customer_email LIKE %s OR customer_name LIKE %s OR customer_phone LIKE %s OR code LIKE %s ORDER BY id DESC LIMIT %d', $like, $like, $like, $like, $limit ), ARRAY_A );
		return array_map( array( __CLASS__, 'typed' ), $rows ?: array() );
	}

	/**
	 * Local dates of the uses of this entitlement that still stand: a booking that failed, was cancelled or had its
	 * unit returned does not count. Used for "at most N uses in D days".
	 */
	public static function use_dates( int $id ): array {
		global $wpdb;
		$l    = self::t( 'entitlement_ledger' );
		$b    = self::t( 'bookings' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.appointment_date AS d, b.created_at AS c FROM {$l} u JOIN {$b} b ON b.id = u.booking_id
			 WHERE u.entitlement_id = %d AND u.reason = 'use'
			 AND NOT EXISTS ( SELECT 1 FROM {$l} r WHERE r.entitlement_id = u.entitlement_id AND r.booking_id = u.booking_id AND r.reason = 'reversal' AND r.delta > 0 )
			 AND b.status NOT IN ('failed','cancelled')", absint( $id ) ), ARRAY_A ) ?: array();
		$out = array();
		foreach ( $rows as $r ) {
			$d = (string) ( $r['d'] ?? '' );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) || '0000-00-00' === $d ) {
				$ts = strtotime( (string) ( $r['c'] ?? '' ) . ' UTC' );
				$d  = $ts ? wp_date( 'Y-m-d', $ts ) : '';
			}
			if ( '' !== $d ) {
				$out[] = $d;
			}
		}
		return $out;
	}

	/** Entitlements whose end date has passed and that have not been closed yet. */
	public static function lapsed( $today, $limit = 200 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'entitlements' ) . " WHERE status = 'active' AND expires_on IS NOT NULL AND expires_on < %s ORDER BY expires_on ASC LIMIT %d", $today, $limit ), ARRAY_A ) ?: array();
		return array_map( array( __CLASS__, 'typed' ), $rows );
	}
}
