<?php
/**
 * Persistence for gifts from the business. This table records what was promised and where delivery has
 * got to. It is not a balance and not a voucher store: points stay in the points ledger and vouchers in
 * growth_redemptions. Every state change is a compare-and-set, so a stale or parallel write cannot win.
 *
 * @package HVACB
 */

namespace HVACB\Loyalty;

use HVACB\Database\Installer;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

class RewardGrantRepository {

	private function table(): string {
		return Installer::table( 'reward_grants' );
	}

	/**
	 * Insert a new gift. Returns its id, or 0 when the unique grant key already exists (or the insert failed).
	 *
	 * @param array $row Columns for the table. grant_key, contact_id, kind, payload_hash and snapshot are required.
	 */
	public function create( array $row ): int {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = array_merge( array(
			'business_id'       => absint( get_option( 'hvacb_business_id', 1 ) ),
			'source_type'       => RewardGrantPolicy::SOURCE_MANUAL,
			'source_id'         => 0,
			'wp_user_id'        => 0,
			'issuer_id'         => 0,
			'origin_booking_id' => null,
			'delivery'          => RewardGrantPolicy::DELIVERY_IMMEDIATE,
			'state'             => RewardGrantPolicy::STATE_ALLOCATED,
			'notify_state'      => 'not_requested',
			'reason_code'       => '',
			'reason_note'       => null,
			'public_message'    => null,
			'child_ref'         => '',
			'attempts'          => 0,
			'next_attempt_at'   => null,
			'last_error'        => '',
			'created_at'        => $now,
			'updated_at'        => $now,
		), $row );
		$suppress = $wpdb->suppress_errors( true ); // a duplicate key is an expected, handled outcome
		$ok       = $wpdb->insert( $this->table(), $data );
		$wpdb->suppress_errors( $suppress );
		return false !== $ok ? (int) $wpdb->insert_id : 0;
	}

	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ?: null;
	}

	public function find_by_key( string $grant_key ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE grant_key = %s', $grant_key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ?: null;
	}

	/**
	 * Move one gift between states only if it is still in $from, and only along a legal path.
	 *
	 * @param array $extra Other columns to set in the same write.
	 */
	public function transition( int $id, string $from, string $to, array $extra = array() ): bool {
		if ( ! RewardGrantPolicy::can_transition( $from, $to ) ) {
			return false;
		}
		global $wpdb;
		$data = array_merge( $extra, array( 'state' => $to, 'updated_at' => current_time( 'mysql', true ) ) );
		if ( RewardGrantPolicy::STATE_ISSUED === $to && ! isset( $data['issued_at'] ) ) {
			$data['issued_at'] = current_time( 'mysql', true );
		}
		$n = $wpdb->update( $this->table(), $data, array( 'id' => $id, 'state' => $from ) );
		return 1 === (int) $n;
	}

	/** Update bookkeeping columns that are not the state (notify state, last error...). */
	public function touch( int $id, array $data ): bool {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		return false !== $wpdb->update( $this->table(), $data, array( 'id' => $id ) );
	}

	/** A customer's gifts, newest first. */
	public function for_contact( int $contact_id, int $limit = 10 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . $this->table() . ' WHERE contact_id = %d ORDER BY id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$contact_id,
			max( 1, min( 50, $limit ) )
		), ARRAY_A );
	}

	/** The most recent gifts for the business, newest first. */
	public function recent( int $business_id, int $limit = 20 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . $this->table() . ' WHERE business_id = %d ORDER BY id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$business_id,
			max( 1, min( 100, $limit ) )
		), ARRAY_A );
	}

	/**
	 * Gifts that need another delivery attempt: waiting and due, or stuck mid-delivery for too long.
	 * Bounded by $limit and served by the (business_id, state, next_attempt_at, id) key.
	 *
	 * @return array[] rows (id, state)
	 */
	public function due( int $business_id, int $max_attempts, string $stale_before_utc, int $limit = 10 ): array {
		global $wpdb;
		$now = current_time( 'mysql', true );
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT id, state, source_type FROM ' . $this->table() . ' WHERE business_id = %d AND attempts < %d AND (
				( state = %s AND ( next_attempt_at IS NULL OR next_attempt_at <= %s ) )
				OR ( state = %s AND updated_at <= %s )
			) ORDER BY id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$business_id,
			$max_attempts,
			RewardGrantPolicy::STATE_ALLOCATED,
			$now,
			RewardGrantPolicy::STATE_ISSUING,
			$stale_before_utc,
			max( 1, min( 50, $limit ) )
		), ARRAY_A );
	}

	/** Count of gifts in a state, for the owner's attention strip. */
	public function count_state( int $business_id, string $state ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE business_id = %d AND state = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$business_id,
			$state
		) );
	}

	/** Held gifts whose customer record has this email. Small and indexed by state through the work key. */
	public function reserved_for_email( int $business_id, string $email ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT id, contact_id, snapshot FROM ' . $this->table() . ' WHERE business_id = %d AND state = %s ORDER BY id ASC LIMIT 200', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$business_id,
			RewardGrantPolicy::STATE_RESERVED
		), ARRAY_A );
		return array_values( array_filter( $rows, static function ( $r ) use ( $email ) {
			$snap = json_decode( (string) $r['snapshot'], true );
			return is_array( $snap ) && strtolower( (string) ( $snap['reserved_email'] ?? '' ) ) === $email;
		} ) );
	}

	/**
	 * Take one of today's slots for this person. True means the slot is theirs; false means the limit is reached.
	 * The row is created at zero if needed, then raised only while it is below the limit, in one statement.
	 */
	public function claim_daily( int $business_id, int $issuer_id, string $day, int $limit ): bool {
		global $wpdb;
		$t = Installer::table( 'reward_grant_counters' );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$t} (business_id, issuer_id, day, n) VALUES (%d, %d, %s, 0)", $business_id, $issuer_id, $day ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET n = n + 1 WHERE business_id = %d AND issuer_id = %d AND day = %s AND n < %d", $business_id, $issuer_id, $day, max( 0, $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return 1 === (int) $done;
	}

	/** Give a slot back (a gift that could not even be saved). Never goes below zero. */
	public function release_daily( int $business_id, int $issuer_id, string $day ): void {
		global $wpdb;
		$t = Installer::table( 'reward_grant_counters' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET n = n - 1 WHERE business_id = %d AND issuer_id = %d AND day = %s AND n > 0", $business_id, $issuer_id, $day ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function used_today( int $business_id, int $issuer_id, string $day ): int {
		global $wpdb;
		$t = Installer::table( 'reward_grant_counters' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT n FROM {$t} WHERE business_id = %d AND issuer_id = %d AND day = %s", $business_id, $issuer_id, $day ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Take the email claim: move notify_state from $from to $to only if it is still $from. */
	public function claim_notify( int $id, string $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		$data = array_merge( $extra, array( 'notify_state' => $to, 'updated_at' => current_time( 'mysql', true ) ) );
		return 1 === (int) $wpdb->update( $this->table(), $data, array( 'id' => $id, 'notify_state' => $from ) );
	}

	/**
	 * One page of the business's gifts, newest first, with simple filters.
	 *
	 * @param array $f state, reason, kind (all optional exact matches).
	 * @return array{rows:array[],total:int}
	 */
	public function page( int $business_id, array $f, int $per_page, int $offset ): array {
		global $wpdb;
		$where = array( 'business_id = %d' );
		$args  = array( $business_id );
		foreach ( array( 'state', 'reason_code', 'kind' ) as $col ) {
			$key = 'reason_code' === $col ? 'reason' : $col;
			if ( ! empty( $f[ $key ] ) ) {
				$where[] = $col . ' = %s';
				$args[]  = (string) $f[ $key ];
			}
		}
		$sql   = implode( ' AND ', $where );
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE ' . $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows  = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . $this->table() . ' WHERE ' . $sql . ' ORDER BY id DESC LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			array_merge( $args, array( max( 1, min( 100, $per_page ) ), max( 0, $offset ) ) )
		), ARRAY_A );
		return array( 'rows' => $rows, 'total' => $total );
	}

	/**
	 * Figures for the results line: gifts given since a date, by kind, and how many vouchers were used.
	 * Read from this table and the voucher table only; the voucher join is by the unique voucher key.
	 *
	 * @return array{given:int,points:int,fixed_minor:int,percent_cap_minor:int,vouchers:int,vouchers_used:int}
	 */
	public function stats( int $business_id, string $since_utc ): array {
		global $wpdb;
		$out  = array( 'given' => 0, 'points' => 0, 'fixed_minor' => 0, 'percent_cap_minor' => 0, 'vouchers' => 0, 'vouchers_used' => 0 );
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT kind, snapshot, grant_key FROM ' . $this->table() . " WHERE business_id = %d AND state = 'issued' AND kind <> 'adjust_points' AND issued_at >= %s ORDER BY id DESC LIMIT 2000", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$business_id,
			$since_utc
		), ARRAY_A );
		$keys = array();
		foreach ( $rows as $r ) {
			$snap  = json_decode( (string) $r['snapshot'], true );
			$draft = is_array( $snap ) && isset( $snap['draft'] ) ? (array) $snap['draft'] : array();
			++$out['given'];
			if ( RewardGrantPolicy::KIND_POINTS === $r['kind'] ) {
				$out['points'] += (int) ( $draft['points'] ?? 0 );
			} else {
				++$out['vouchers'];
				$keys[] = RewardGrantPolicy::voucher_key( (string) $r['grant_key'] );
				if ( RewardGrantPolicy::KIND_FIXED === $r['kind'] ) {
					$out['fixed_minor'] += (int) ( $draft['value_minor'] ?? 0 );
				} else {
					$out['percent_cap_minor'] += (int) ( $draft['max_discount_minor'] ?? 0 );
				}
			}
		}
		foreach ( array_chunk( $keys, 200 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$out['vouchers_used'] += (int) $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Installer::table( 'growth_redemptions' ) . " WHERE status = 'used' AND redemption_key IN ({$marks})", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$chunk
			) );
		}
		return $out;
	}
}
