<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Database access for bookings and their lines (minor-unit money columns).
 * The caller (BookingService) holds the slot lock; this class only writes
 * the booking and its items together in one transaction.
 * The admin list queries live in BookingListQuery.
 */
class BookingRepository {

	private $table;
	private $items;

	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'hvacb_bookings';
		$this->items = $wpdb->prefix . 'hvacb_booking_items';
	}

	/** @return int|\WP_Error new booking row id */
	public function create( array $data, array $items ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$data += array( 'created_at' => $now, 'updated_at' => $now );
		$wpdb->query( 'START TRANSACTION' );
		if ( false === $wpdb->insert( $this->table, $data, self::formats( $data ) ) ) {
			$error = $wpdb->last_error;
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'booking_create_failed', $error ?: 'Unable to create booking.' );
		}
		$id = (int) $wpdb->insert_id;
		// A line inherits its business from the booking it belongs to, exactly as
		// replace_items() already does. Before this, create() left the column to its
		// `DEFAULT 1`, so a booking on any other business would own lines marked 1.
		$business_id = isset( $data['business_id'] ) ? (int) $data['business_id'] : \HVACB\Core\BusinessContext::business_id();
		foreach ( $items as $item ) {
			$row = array(
				'business_id'      => $business_id,
				'booking_id'       => $id,
				'product_id'       => (int) $item['product_id'],
				'variant_id'       => isset( $item['variant_id'] ) ? (int) $item['variant_id'] : null,
				'product_name'     => (string) $item['name'],
				'sku'              => $item['sku'] ?? null,
				'quantity'         => (int) $item['quantity'],
				'duration_minutes' => (int) ( $item['duration_minutes'] ?? 0 ),
				'unit_minor'       => (int) $item['unit_minor'],
				'line_minor'       => (int) $item['line_minor'],
				'pricing_mode'     => (string) ( $item['pricing_mode'] ?? 'fixed' ),
				'components'       => ! empty( $item['components'] ) ? wp_json_encode( $item['components'] ) : null,
				'created_at'       => $now,
			);
			if ( false === $wpdb->insert( $this->items, $row, self::formats( $row ) ) ) {
				$error = $wpdb->last_error;
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'booking_items_failed', $error ?: 'Unable to save booking items.' );
			}
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$error = $wpdb->last_error;
			// A failed COMMIT does not prove the server did not commit: the connection
			// can drop after the write is durable. So the outcome is UNKNOWN, not failed.
			// ROLLBACK is still issued, because leaving a half-open transaction on a
			// connection that the rest of the request will reuse is worse than a rollback
			// that may be a no-op. The caller must not retry on its own; a client retry is
			// safe only through the unique idempotency_key, which find_by_idempotency_key()
			// checks before this method is ever reached.
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error(
				'booking_commit_failed',
				__( 'The booking could not be confirmed. Check whether it was created before trying again.', 'hvacb' ),
				array( 'outcome' => 'unknown', 'booking_row_id' => $id, 'db_error' => $error )
			);
		}
		return $id;
	}

	/** Swap the lines of a booking in one transaction (used when staff price an enquiry). */
	public function replace_items( int $id, array $items ): bool {
		global $wpdb;
		$booking = $this->find( $id );
		if ( ! $booking || (int) $booking['business_id'] < 1 ) { return false;
		}
		$business_id = (int) $booking['business_id'];
		$now = current_time( 'mysql', true );
		$wpdb->query( 'START TRANSACTION' );
		if ( false === $wpdb->delete( $this->items, array( 'booking_id' => $id ), array( '%d' ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		foreach ( $items as $item ) {
			$row = array(
				'business_id' => $business_id, 'booking_id' => $id, 'product_id' => (int) $item['product_id'], 'variant_id' => isset( $item['variant_id'] ) ? (int) $item['variant_id'] : null,
				'product_name' => (string) $item['name'], 'sku' => $item['sku'] ?? null, 'quantity' => (int) $item['quantity'],
				'duration_minutes' => (int) ( $item['duration_minutes'] ?? 0 ), 'unit_minor' => (int) $item['unit_minor'], 'line_minor' => (int) $item['line_minor'],
				'pricing_mode' => (string) ( $item['pricing_mode'] ?? 'fixed' ), 'components' => ! empty( $item['components'] ) ? wp_json_encode( $item['components'] ) : null, 'created_at' => $now,
			);
			if ( false === $wpdb->insert( $this->items, $row, self::formats( $row ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			// Same uncertainty as create(): roll back so the connection is not left inside
			// a transaction, and report failure. Callers re-read the lines before acting.
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		return true;
	}

	public function find( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", absint( $id ) ), ARRAY_A );
	}

	public function find_by_public_id( $booking_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE booking_id = %s", sanitize_text_field( (string) $booking_id ) ), ARRAY_A );
	}

	public function find_by_idempotency_key( $key ) {
		global $wpdb;
		if ( '' === (string) $key ) { return null;
		}
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE idempotency_key = %s", (string) $key ), ARRAY_A );
	}

	public function items( $id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->items} WHERE booking_id = %d ORDER BY id", absint( $id ) ), ARRAY_A );
	}

	/** Lines for many bookings in one query: booking id => rows. */
	public function items_for( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) { return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->items} WHERE booking_id IN ($in) ORDER BY id", $ids ), ARRAY_A ) ?: array();
		$out  = array();
		foreach ( $rows as $r ) { $out[ (int) $r['booking_id'] ][] = $r;
		}
		return $out;
	}

	public function update( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		return false !== $wpdb->update( $this->table, $data, array( 'id' => absint( $id ) ), self::formats( $data ), array( '%d' ) );
	}

	/**
	 * Compare-and-set update: applies only if the row still has the status
	 * columns the caller read, so two staff actions cannot both win.
	 */
	public function transition( array $booking, array $changes ) {
		global $wpdb;
		$changes['updated_at'] = current_time( 'mysql', true );
		$where = array(
			'id'                  => (int) $booking['id'],
			'status'              => (string) $booking['status'],
			'confirmation_status' => (string) $booking['confirmation_status'],
			'fulfilment_status'   => (string) $booking['fulfilment_status'],
		);
		$affected = $wpdb->update( $this->table, $changes, $where, self::formats( $changes ), array( '%d', '%s', '%s', '%s' ) );
		return 1 === $affected;
	}

	public function staff_filter_options(): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}hvacb_staff WHERE status = 'active' ORDER BY name", ARRAY_A ) ?: array();
	}

	/** The FluentCart order linked to a booking, or null. */
	public function order_link( $booking_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}hvacb_order_links WHERE booking_id = %d AND role = 'primary' ORDER BY id DESC LIMIT 1", absint( $booking_id ) ), ARRAY_A ) ?: null;
	}

	private static function formats( array $row ): array {
		return array_map( static function ( $v ) { return is_int( $v ) ? '%d' : '%s'; }, $row );
	}
}
