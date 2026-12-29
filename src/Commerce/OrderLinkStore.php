<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Persistence for booking-to-order links; the idempotency anchor. */
class OrderLinkStore {
	const PREPARING = 'preparing';
	const CREATED   = 'created';
	const READY     = 'ready';
	const ATTENTION = 'needs_attention';

	private function table() {
		return \HVACB\Database\Installer::table( 'order_links' );
	}

	/** @return array|null */
	public function by_key_hash( $hash, $for_update = false ) {
		global $wpdb;
		$sql = 'SELECT * FROM ' . $this->table() . ' WHERE request_key_hash = %s' . ( $for_update ? ' FOR UPDATE' : '' );
		return $wpdb->get_row( $wpdb->prepare( $sql, $hash ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return array|null */
	public function by_order_id( $order_id, $provider = 'fluentcart' ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . $this->table() . ' WHERE provider = %s AND order_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$provider,
			(int) $order_id
		), ARRAY_A ) ?: null;
	}

	/**
	 * The booking's primary order link — the one order a booking owns.
	 *
	 * Only rows that already carry an order_id are returned, so a caller never
	 * sees a reserved-but-unfinished intent as though it were payable. Ordered
	 * by id so a booking that somehow holds more than one primary row resolves
	 * to the first and oldest, never to an arbitrary later one.
	 *
	 * @return array|null
	 */
	public function primary_by_booking_id( $booking_id, $provider = 'fluentcart' ) {
		if ( (int) $booking_id < 1 ) {
			return null;
		}
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . $this->table() . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			' WHERE provider = %s AND booking_id = %d AND role = %s AND order_id IS NOT NULL AND order_id > 0 ORDER BY id ASC LIMIT 1',
			$provider,
			(int) $booking_id,
			'primary'
		), ARRAY_A ) ?: null;
	}

	/** Insert the intent; returns the new id, or 0 when the key already exists. */
	public function insert_intent( OrderRequest $r, $role = 'primary' ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$ok = $wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO ' . $this->table() . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			' (booking_id, role, provider, state, request_key_hash, payload_hash, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s)',
			$r->booking_id, $role, 'fluentcart', self::PREPARING, $r->request_key_hash(), $r->payload_hash(), $now, $now
		) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/** Never let racing refund callbacks regress confirmed native progress. */
	public function advance_points_reversed( $id, $target ): bool {
		if ( (int) $id < 1 || (int) $target < 0 ) { return false;
		}
		global $wpdb;
		return false !== $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}hvacb_order_links
			 SET points_reversed=GREATEST(points_reversed,%d),updated_at=%s WHERE id=%d",
			(int) $target, current_time( 'mysql', true ), (int) $id
		) );
	}

	public function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = current_time( 'mysql', true );
		return false !== $wpdb->update( $this->table(), $fields, array( 'id' => (int) $id ) );
	}
}
