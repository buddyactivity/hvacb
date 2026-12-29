<?php
namespace HVACB\Profiles;

use HVACB\Core\BusinessContext;
use HVACB\Database\Installer;

defined( 'ABSPATH' ) || exit;

/** The only code that reads or writes profile tables, so the storage can later be swapped. */
final class ProfileStore {

	private static function profiles(): string {
		return Installer::table( 'service_profiles' );
	}

	private static function visits(): string {
		return Installer::table( 'profile_visits' );
	}

	private static function decode( ?array $row ): ?array {
		if ( $row ) {
			$v = json_decode( (string) $row['values_json'], true );
			$row['values'] = is_array( $v ) ? $v : array();
		}
		return $row;
	}

	public static function find( int $id ): ?array {
		global $wpdb;
		return self::decode( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::profiles() . ' WHERE id = %d AND business_id = %d', $id, BusinessContext::business_id() ), ARRAY_A ) );
	}

	/** Active profiles of one customer. A profile belongs to one email; a phone number never opens it. */
	public static function owned( string $email, string $type ): array {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::profiles() . " WHERE business_id = %d AND owner_email = %s AND type = %s AND status = 'active' ORDER BY id LIMIT 100", BusinessContext::business_id(), $email, $type ), ARRAY_A ) ?: array();
		return array_map( array( __CLASS__, 'decode' ), $rows );
	}

	/** Profiles of the given type only; profiles of another industry's type stay hidden. */
	public static function search( string $term, int $limit = 50, string $type = '' ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $term ) . '%';
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::profiles() . ' WHERE business_id = %d AND (%s = \'\' OR type = %s) AND (owner_email LIKE %s OR label LIKE %s OR values_json LIKE %s) ORDER BY updated_at DESC LIMIT %d', BusinessContext::business_id(), $type, $type, $like, $like, $like, $limit ), ARRAY_A ) ?: array();
		return array_map( array( __CLASS__, 'decode' ), $rows );
	}

	public static function create( string $email, string $type, string $label, array $values, int $booking ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$ok  = $wpdb->insert( self::profiles(), array(
			'business_id' => BusinessContext::business_id(), 'owner_email' => strtolower( trim( $email ) ), 'type' => $type, 'label' => $label,
			'status' => 'active', 'values_json' => wp_json_encode( (object) $values ), 'created_booking_id' => $booking, 'created_at' => $now, 'updated_at' => $now,
		) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function update( int $id, array $fields ): void {
		global $wpdb;
		if ( isset( $fields['values'] ) ) {
			$fields['values_json'] = wp_json_encode( (object) $fields['values'] );
			unset( $fields['values'] );
		}
		$fields['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::profiles(), $fields, array( 'id' => $id, 'business_id' => BusinessContext::business_id() ) );
	}

	/** Visit rows of one booking, keyed "variant:unit". */
	public static function visits_for( int $booking ): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::visits() . ' WHERE booking_id = %d ORDER BY id', $booking ), ARRAY_A ) ?: array() as $row ) {
			$out[ (int) $row['variant_id'] . ':' . (int) $row['unit_no'] ] = self::decode( $row );
		}
		return $out;
	}

	public static function save_visit( int $booking, int $product, int $variant, int $unit, array $fields ): void {
		global $wpdb;
		if ( isset( $fields['values'] ) ) {
			$fields['values_json'] = wp_json_encode( (object) $fields['values'] );
			unset( $fields['values'] );
		}
		$now = current_time( 'mysql', true );
		$id  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::visits() . ' WHERE booking_id = %d AND variant_id = %d AND unit_no = %d', $booking, $variant, $unit ) );
		if ( $id ) {
			$wpdb->update( self::visits(), $fields + array( 'updated_at' => $now ), array( 'id' => $id ) );
			return;
		}
		$wpdb->insert( self::visits(), $fields + array(
			'business_id' => BusinessContext::business_id(), 'booking_id' => $booking, 'product_id' => $product, 'variant_id' => $variant,
			'unit_no' => $unit, 'values_json' => '{}', 'created_at' => $now, 'updated_at' => $now,
		) );
	}

	/** Profile ids on a booking for one service: id, 0 unknown, -1 a different unit. @return int[] */
	public static function units_on( int $booking, int $product ): array {
		$out = array();
		foreach ( self::visits_for( $booking ) as $v ) {
			if ( (int) $v['product_id'] === $product ) {
				$out[] = (int) $v['profile_id'] ?: ( (int) $v['is_new'] ? -1 : 0 );
			}
		}
		return $out;
	}

	/** Completed visits of one profile, newest first. */
	public static function history( int $profile, int $limit = 20 ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT b.id, b.booking_id, b.completed_at, b.appointment_date, b.staff_id, v.product_id, v.variant_id FROM ' . self::visits() . ' v JOIN ' . Installer::table( 'bookings' ) . ' b ON b.id = v.booking_id '
			. "WHERE v.profile_id = %d AND b.status = 'success' AND b.fulfilment_status = 'completed' AND b.is_test = 0 ORDER BY b.completed_at DESC LIMIT %d", $profile, $limit
		), ARRAY_A ) ?: array();
	}

	/** Warranties still running on one unit, ending soonest first. Cancelled and unfinished jobs never count. */
	public static function warranties( int $profile, string $today ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT v.warranty_note, v.warranty_until, b.id, b.booking_id FROM ' . self::visits() . ' v JOIN ' . Installer::table( 'bookings' ) . ' b ON b.id = v.booking_id '
			. "WHERE v.profile_id = %d AND v.warranty_until >= %s AND b.status = 'success' AND b.fulfilment_status = 'completed' AND b.is_test = 0 ORDER BY v.warranty_until LIMIT 20", $profile, $today
		), ARRAY_A ) ?: array();
	}

	/** Active units that have at least one date field filled in. */
	public static function dated( array $type ): array {
		global $wpdb;
		$likes = array();
		foreach ( $type['fields'] as $key => $f ) {
			if ( 'date' === $f['type'] ) {
				$likes[] = $wpdb->prepare( 'values_json LIKE %s', '%' . $wpdb->esc_like( '"' . $key . '"' ) . '%' );
			}
		}
		if ( ! $likes ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::profiles() . " WHERE business_id = %d AND type = %s AND status = 'active' AND (" . implode( ' OR ', $likes ) . ') ORDER BY id LIMIT 5000', BusinessContext::business_id(), $type['key'] ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL -- every fragment prepared above
		return array_map( array( __CLASS__, 'decode' ), $rows );
	}

	public static function by_email( string $email ): array {
		global $wpdb;
		return array_map( array( __CLASS__, 'decode' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::profiles() . ' WHERE owner_email = %s', strtolower( $email ) ), ARRAY_A ) ?: array() );
	}

	/** Erase a customer's profiles and the unit details kept on their visits. */
	public static function erase( string $email ): int {
		global $wpdb;
		$ids = array_map( 'intval', array_column( self::by_email( $email ), 'id' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE v FROM ' . self::visits() . ' v JOIN ' . Installer::table( 'bookings' ) . ' b ON b.id = v.booking_id WHERE b.customer_email = %s', strtolower( $email ) ) );
		foreach ( $ids as $id ) {
			$wpdb->delete( self::visits(), array( 'profile_id' => $id ) );
			$wpdb->delete( self::profiles(), array( 'id' => $id ) );
		}
		return count( $ids );
	}
}