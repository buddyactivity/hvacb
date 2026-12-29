<?php
/**
 * Challenges: persistence. Every state change is a compare-and-set, every insert is safe to repeat, every list is
 * bounded and indexed. Nothing here holds a balance; rewards live in the gift records.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

use HVACB\Core\BusinessContext;
use HVACB\Database\Installer;

defined( 'ABSPATH' ) || exit;

final class ChallengeStore {
	private function t( string $name ): string {
		return Installer::table( $name );
	}

	private function biz(): int {
		return (int) BusinessContext::business_id();
	}

	private static function now(): string {
		return current_time( 'mysql', true );
	}

	/* ------------------------------------------------------------ challenges */

	public function create_challenge( string $name, array $config, int $by ): int {
		global $wpdb;
		$now = self::now();
		$ok  = $wpdb->insert( $this->t( 'challenges' ), array(
			'business_id' => $this->biz(), 'name' => $name, 'status' => 'draft', 'config' => (string) wp_json_encode( $config ),
			'revision' => 1, 'created_by' => $by, 'created_at' => $now, 'updated_at' => $now,
		) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public function challenge( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenges' ) . ' WHERE id = %d AND business_id = %d', $id, $this->biz() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	/** @return array[] newest first, bounded. */
	public function challenges( array $statuses = array(), int $limit = 50 ): array {
		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );
		$sql   = 'SELECT * FROM ' . $this->t( 'challenges' ) . ' WHERE business_id = %d';
		$args  = array( $this->biz() );
		if ( $statuses ) {
			$sql  .= ' AND status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$args  = array_merge( $args, array_values( $statuses ) );
		}
		$args[] = $limit;
		return (array) $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY id DESC LIMIT %d', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function set_challenge( int $id, string $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		$data = array_merge( $extra, array( 'status' => $to, 'updated_at' => self::now() ) );
		return 1 === (int) $wpdb->update( $this->t( 'challenges' ), $data, array( 'id' => $id, 'business_id' => $this->biz(), 'status' => $from ) );
	}

	public function save_challenge( int $id, string $name, array $config, bool $bump ): bool {
		global $wpdb;
		$rev = $bump ? 'revision + 1' : 'revision';
		return false !== $wpdb->query( $wpdb->prepare( 'UPDATE ' . $this->t( 'challenges' ) . " SET name = %s, config = %s, revision = {$rev}, updated_at = %s WHERE id = %d AND business_id = %d", $name, (string) wp_json_encode( $config ), self::now(), $id, $this->biz() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** True when any challenge is active: the cheap switch that keeps order events free for everyone else. */
	public function any_active(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . $this->t( 'challenges' ) . " WHERE business_id = %d AND status = 'active' LIMIT 1", $this->biz() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/* ------------------------------------------------------------ rounds */

	public function round( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_rounds' ) . ' WHERE id = %d AND business_id = %d', $id, $this->biz() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	public function round_by_key( int $challenge_id, string $key ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_rounds' ) . ' WHERE business_id = %d AND challenge_id = %d AND occurrence_key = %s', $this->biz(), $challenge_id, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	/** Insert a round once. A repeat (cron overlap) returns the existing round id. */
	public function create_round( int $challenge_id, string $key, int $revision, array $window, array $snapshot ): int {
		global $wpdb;
		$existing = $this->round_by_key( $challenge_id, $key );
		if ( $existing ) {
			return (int) $existing['id'];
		}
		$json = (string) wp_json_encode( $snapshot );
		$now  = self::now();
		$wpdb->suppress_errors( true );
		$ok = $wpdb->insert( $this->t( 'challenge_rounds' ), array(
			'business_id' => $this->biz(), 'challenge_id' => $challenge_id, 'occurrence_key' => $key, 'revision' => $revision,
			'state' => RoundState::SCHEDULED, 'start_utc' => gmdate( 'Y-m-d H:i:s', $window['start_ts'] ), 'end_utc' => gmdate( 'Y-m-d H:i:s', $window['end_ts'] ),
			'cutoff_utc' => gmdate( 'Y-m-d H:i:s', $window['cutoff_ts'] ), 'snapshot' => $json, 'snapshot_digest' => hash( 'sha256', $json ),
			'created_at' => $now, 'updated_at' => $now,
		) );
		$wpdb->suppress_errors( false );
		if ( $ok ) {
			return (int) $wpdb->insert_id;
		}
		$again = $this->round_by_key( $challenge_id, $key ); // lost a race to a parallel worker
		return $again ? (int) $again['id'] : 0;
	}

	public function transition_round( int $id, string $from, string $to, array $extra = array() ): bool {
		if ( ! RoundState::can( $from, $to ) ) {
			return false;
		}
		global $wpdb;
		$data = array_merge( $extra, array( 'state' => $to, 'updated_at' => self::now() ) );
		return 1 === (int) $wpdb->update( $this->t( 'challenge_rounds' ), $data, array( 'id' => $id, 'business_id' => $this->biz(), 'state' => $from ) );
	}

	public function touch_round( int $id, array $data ): bool {
		global $wpdb;
		$data['updated_at'] = self::now();
		return false !== $wpdb->update( $this->t( 'challenge_rounds' ), $data, array( 'id' => $id, 'business_id' => $this->biz() ) );
	}

	/** @return array[] rounds of one challenge, newest first. */
	public function rounds_of( int $challenge_id, int $limit = 12 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_rounds' ) . ' WHERE business_id = %d AND challenge_id = %d ORDER BY id DESC LIMIT %d', $this->biz(), $challenge_id, max( 1, min( 50, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return array[] rounds in these states, oldest first, bounded. */
	public function rounds_in( array $states, int $limit = 50 ): array {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_rounds' ) . " WHERE business_id = %d AND state IN ({$in}) ORDER BY id ASC LIMIT %d", array_merge( array( $this->biz() ), array_values( $states ), array( max( 1, min( 100, $limit ) ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Take the finalizing lease in one conditional update. Only one worker gets it. */
	public function claim_round( int $id, int $lease_secs = 600 ): bool {
		global $wpdb;
		$now   = self::now();
		$until = gmdate( 'Y-m-d H:i:s', time() + $lease_secs );
		$n     = $wpdb->query( $wpdb->prepare( 'UPDATE ' . $this->t( 'challenge_rounds' ) . " SET attempts = attempts + 1, next_attempt_at = %s, updated_at = %s WHERE id = %d AND business_id = %d AND state = 'finalizing' AND (next_attempt_at IS NULL OR next_attempt_at <= %s)", $until, $now, $id, $this->biz(), $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return 1 === (int) $n;
	}

	/* ------------------------------------------------------------ order evidence */

	public function order( int $round_id, int $order_id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_orders' ) . ' WHERE round_id = %d AND order_id = %d', $round_id, $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	/** Insert or update the evidence row for one order in one round. */
	public function save_order( int $round_id, int $order_id, array $row ): void {
		global $wpdb;
		$row['updated_at'] = self::now();
		$have              = $this->order( $round_id, $order_id );
		if ( $have ) {
			$wpdb->update( $this->t( 'challenge_orders' ), $row, array( 'id' => (int) $have['id'] ) );
			return;
		}
		$wpdb->suppress_errors( true );
		$ok = $wpdb->insert( $this->t( 'challenge_orders' ), array_merge( $row, array( 'business_id' => $this->biz(), 'round_id' => $round_id, 'order_id' => $order_id ) ) );
		$wpdb->suppress_errors( false );
		if ( ! $ok && ( $again = $this->order( $round_id, $order_id ) ) ) { // a parallel event inserted it first
			$wpdb->update( $this->t( 'challenge_orders' ), $row, array( 'id' => (int) $again['id'] ) );
		}
	}

	public function count_orders( int $round_id, string $verdict ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $this->t( 'challenge_orders' ) . ' WHERE round_id = %d AND verdict = %s', $round_id, $verdict ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Keyset page of one round's orders in a verdict. @return array[] */
	public function orders_page( int $round_id, string $verdict, int $after_id, int $limit = 500 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, order_id, contact_id, net_minor, qualified_utc, reason FROM ' . $this->t( 'challenge_orders' ) . ' WHERE round_id = %d AND verdict = %s AND id > %d ORDER BY id ASC LIMIT %d', $round_id, $verdict, $after_id, max( 1, min( 1000, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Count of one customer's orders in a round, by verdict. */
	public function count_contact_orders( int $round_id, int $contact_id, string $verdict ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $this->t( 'challenge_orders' ) . ' WHERE round_id = %d AND contact_id = %d AND verdict = %s', $round_id, $contact_id, $verdict ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Rounds a customer can be shown, newest first, bounded. */
	public function shown_rounds( int $limit = 6 ): array {
		global $wpdb;
		$in = "'finalized','closed','open','grace'";
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_rounds' ) . " WHERE business_id = %d AND state IN ({$in}) ORDER BY id DESC LIMIT %d", $this->biz(), max( 1, min( 12, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Orders for one booking in rounds that are still taking changes. @return array[] */
	public function orders_of_booking( int $booking_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_orders' ) . ' WHERE booking_id = %d ORDER BY id ASC LIMIT 50', $booking_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/* ------------------------------------------------------------ entries and allocations */

	public function save_entry( int $round_id, int $contact_id, string $ref, int $count, int $spend, int $first_ts ): void {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$wpdb->insert( $this->t( 'challenge_entries' ), array(
			'business_id' => $this->biz(), 'round_id' => $round_id, 'contact_id' => $contact_id, 'entry_ref' => $ref,
			'order_count' => $count, 'spend_minor' => $spend, 'first_ts' => $first_ts, 'created_at' => self::now(),
		) );
		$wpdb->suppress_errors( false ); // a repeat of the same frozen entry is ignored by the unique key.
	}

	public function entries( int $round_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_entries' ) . ' WHERE round_id = %d ORDER BY id ASC LIMIT 20001', $round_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Entries still owed the results notice, in rounds that are finalized or closed. @return array[] */
	public function entries_to_notify( int $limit = 25 ): array {
		global $wpdb;
		$e = $this->t( 'challenge_entries' );
		$r = $this->t( 'challenge_rounds' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.* FROM {$e} e JOIN {$r} r ON r.id = e.round_id WHERE e.business_id = %d AND e.result = 'not_selected' AND e.mail_state = 'pending' AND r.state IN ('finalized','closed') ORDER BY e.id ASC LIMIT %d", $this->biz(), max( 1, min( 50, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Move one entry's mail state only if it is still in $from: the claim that keeps it to one email per round. */
	public function claim_entry_mail( int $id, string $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->update( $this->t( 'challenge_entries' ), array_merge( $extra, array( 'mail_state' => $to ) ), array( 'id' => $id, 'business_id' => $this->biz(), 'mail_state' => $from ) );
	}

	public function entry_for( int $round_id, int $contact_id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_entries' ) . ' WHERE round_id = %d AND contact_id = %d', $round_id, $contact_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	public function set_entry_results( int $round_id, array $winner_entry_ids ): void {
		global $wpdb;
		$t = $this->t( 'challenge_entries' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET result = 'not_selected' WHERE round_id = %d AND result = 'pending'", $round_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array_chunk( array_map( 'intval', $winner_entry_ids ), 100 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET result = 'won' WHERE round_id = %d AND id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $round_id ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/** Insert one frozen prize slot; a repeat is ignored. @return int allocation id, 0 on failure */
	public function save_allocation( int $round_id, int $entry_id, int $contact_id, int $tier, int $slot, int $rank, string $key, array $prize ): int {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$now = self::now();
		$wpdb->insert( $this->t( 'challenge_allocations' ), array(
			'business_id' => $this->biz(), 'round_id' => $round_id, 'entry_id' => $entry_id, 'contact_id' => $contact_id, 'tier' => $tier, 'slot' => $slot,
			'rank_n' => $rank, 'alloc_key' => $key, 'prize' => (string) wp_json_encode( $prize ), 'release_at' => $now, 'created_at' => $now, 'updated_at' => $now,
		) );
		$wpdb->suppress_errors( false );
		$a = $this->allocation_by_key( $key );
		return $a ? (int) $a['id'] : 0;
	}

	public function allocation( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_allocations' ) . ' WHERE id = %d AND business_id = %d', $id, $this->biz() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	public function allocation_by_key( string $key ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_allocations' ) . ' WHERE alloc_key = %s', $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	public function allocations_of( int $round_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_allocations' ) . ' WHERE round_id = %d ORDER BY tier ASC, slot ASC LIMIT 2000', $round_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function allocation_for( int $round_id, int $contact_id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->t( 'challenge_allocations' ) . ' WHERE round_id = %d AND contact_id = %d', $round_id, $contact_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	/** Allocations still to be turned into a reward, only in finalized rounds. @return array[] */
	public function due_allocations( int $limit = 20 ): array {
		global $wpdb;
		$a = $this->t( 'challenge_allocations' );
		$r = $this->t( 'challenge_rounds' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.* FROM {$a} a JOIN {$r} r ON r.id = a.round_id WHERE a.business_id = %d AND a.status IN ('allocated','waiting_account') AND (a.release_at IS NULL OR a.release_at <= %s) AND r.state IN ('finalized','closed') ORDER BY a.id ASC LIMIT %d", $this->biz(), self::now(), max( 1, min( 50, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** True when any allocation of this round still waits for its reward. */
	public function due_allocations_in_round( int $round_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . $this->t( 'challenge_allocations' ) . " WHERE round_id = %d AND status IN ('allocated','waiting_account') LIMIT 1", $round_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function set_allocation( int $id, array $data ): bool {
		global $wpdb;
		$data['updated_at'] = self::now();
		return false !== $wpdb->update( $this->t( 'challenge_allocations' ), $data, array( 'id' => $id, 'business_id' => $this->biz() ) );
	}

	/** Move an allocation between statuses only if it is still in $from. */
	public function move_allocation( int $id, string $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		$data = array_merge( $extra, array( 'status' => $to, 'updated_at' => self::now() ) );
		return 1 === (int) $wpdb->update( $this->t( 'challenge_allocations' ), $data, array( 'id' => $id, 'business_id' => $this->biz(), 'status' => $from ) );
	}
}
