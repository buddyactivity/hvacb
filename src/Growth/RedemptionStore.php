<?php
namespace HVACB\Growth;

use HVACB\Database\Installer;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Persistence for rewards customers hold. Status changes are guarded so a stale write cannot win. */
class RedemptionStore {
	private function table() {
		return Installer::table( 'growth_redemptions' );
	}

	/** @return int new id, or 0 if the key already exists */
	public function create( array $r ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = array_merge( array(
			'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ), 'redemption_key' => '', 'customer_id' => 0, 'wp_user_id' => 0,
			'booking_id' => null, 'reward_type' => 'fixed_discount', 'reward_label' => '', 'points_cost' => 0, 'status' => 'issued',
			'redemption_code' => '', 'data' => null, 'created_at' => $now, 'updated_at' => $now,
		), $r );
		if ( '' === $row['redemption_code'] ) {
			$row['redemption_code'] = strtoupper( substr( bin2hex( random_bytes( 6 ) ), 0, 10 ) );
		}
		return false !== $wpdb->insert( $this->table(), $row ) ? (int) $wpdb->insert_id : 0;
	}

	public function find( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE id = %d', absint( $id ) ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function find_by_key( $key ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE redemption_key = %s', $key ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Issued rewards not yet attached to a booking, oldest first. */
	public function held_by_contact( $contact_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . $this->table() . " WHERE customer_id = %d AND status = 'issued' AND booking_id IS NULL ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			absint( $contact_id )
		), ARRAY_A );
	}

	/** A customer's rewards, newest first (the portal hides the ones that cannot be used). */
	public function for_user( $user_id, $limit = 30 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT reward_label, points_cost, status, redemption_code, data FROM ' . $this->table() . ' WHERE wp_user_id = %d ORDER BY id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			absint( $user_id ), (int) $limit
		), ARRAY_A );
	}

	public function for_booking( $booking_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . $this->table() . ' WHERE booking_id = %d ORDER BY id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			absint( $booking_id )
		), ARRAY_A );
	}

	/** Bounded retries for failed, not ambiguous, myCred returns. */
	public function pending_point_returns( $limit = 25 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}hvacb_growth_redemptions
			 WHERE business_id=%d AND status='return_pending' AND points_cost>0
			 ORDER BY updated_at ASC LIMIT %d",
			absint( get_option( 'hvacb_business_id', 1 ) ), max( 1, min( 50, (int) $limit ) )
		), ARRAY_A );
	}

	/** Move one reward between states only if it is still in $from. */
	public function transition( $id, $from, $to, array $extra = array() ) {
		if ( ! RedemptionState::can( $from, $to ) ) {
			return false;
		}
		global $wpdb;
		$data = array_merge( $extra, array( 'status' => $to, 'updated_at' => current_time( 'mysql', true ) ) );
		if ( RedemptionState::USED === $to ) {
			$data['redeemed_at'] = current_time( 'mysql', true );
		}
		$n = $wpdb->update( $this->table(), $data, array( 'id' => absint( $id ), 'status' => $from ) );
		return 1 === (int) $n;
	}
}
