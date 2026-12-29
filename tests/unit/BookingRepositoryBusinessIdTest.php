<?php
/**
 * Regression tests for the 3.13.2 booking-write fixes.
 *
 * These drive BookingRepository against a recording $wpdb stub, so the SQL
 * contract can be asserted without a database:
 *   - every booking item row carries its parent booking's business_id;
 *   - a failed COMMIT does not leave the transaction open.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Booking\BookingRepository;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Booking\BookingRepository (business id and transactions)' );

/** Records every insert and statement; can be told to fail a given step. */
final class HvacbFakeWpdb {

	public $prefix     = 'wp_';
	public $insert_id  = 0;
	public $last_error = '';

	/** @var array<int,array{table:string,row:array}> */
	public $inserts = array();
	/** @var string[] */
	public $statements = array();
	/** @var array<int,array{table:string,where:array}> */
	public $deletes = array();

	/** Step name that must return false: 'booking', 'item', 'commit', 'delete'. */
	public $fail_on = '';
	/** Row returned by get_row(), i.e. the parent booking for replace_items(). */
	public $row = null;

	private $next_id = 500;

	public function insert( $table, $row, $formats = null ) {
		$is_item = false !== strpos( $table, 'booking_items' );
		if ( ( $is_item && 'item' === $this->fail_on ) || ( ! $is_item && 'booking' === $this->fail_on ) ) {
			$this->last_error = 'forced insert failure';
			return false;
		}
		$this->inserts[] = array( 'table' => $table, 'row' => $row );
		$this->insert_id = ++$this->next_id;
		return 1;
	}

	public function query( $sql ) {
		$this->statements[] = $sql;
		if ( 'COMMIT' === $sql && 'commit' === $this->fail_on ) {
			$this->last_error = 'forced commit failure';
			return false;
		}
		return 1;
	}

	public function delete( $table, $where, $formats = null ) {
		$this->deletes[] = array( 'table' => $table, 'where' => $where );
		return 'delete' === $this->fail_on ? false : 1;
	}

	public function get_row( $sql, $output = null ) {
		return $this->row;
	}

	public function prepare( $sql, ...$args ) {
		return $sql;
	}

	/** Item rows only, in insert order. */
	public function item_rows() {
		$out = array();
		foreach ( $this->inserts as $i ) {
			if ( false !== strpos( $i['table'], 'booking_items' ) ) {
				$out[] = $i['row'];
			}
		}
		return $out;
	}
}

function hvacb_fake_wpdb( array $props = array() ): HvacbFakeWpdb {
	$db = new HvacbFakeWpdb();
	foreach ( $props as $k => $v ) {
		$db->$k = $v;
	}
	$GLOBALS['wpdb'] = $db;
	return $db;
}

function hvacb_item( int $product_id = 101, int $qty = 1 ): array {
	return array( 'product_id' => $product_id, 'name' => 'Service ' . $product_id, 'quantity' => $qty, 'unit_minor' => 50000, 'line_minor' => 50000 * $qty );
}

test( 'every item row carries the business id of its parent booking', function () {
	$db   = hvacb_fake_wpdb();
	$repo = new BookingRepository();
	$id   = $repo->create( array( 'business_id' => 7, 'booking_id' => 'HB-1' ), array( hvacb_item( 101 ), hvacb_item( 102, 2 ) ) );

	assert_true( is_int( $id ), 'create returns the new row id' );
	$items = $db->item_rows();
	assert_same( 2, count( $items ) );
	foreach ( $items as $row ) {
		assert_true( array_key_exists( 'business_id', $row ), 'the column must be written, not left to its DEFAULT' );
		assert_same( 7, $row['business_id'], 'the item inherits the booking business, not the option default of 1' );
	}
} );

test( 'items are linked to the booking row that was just created', function () {
	$db   = hvacb_fake_wpdb();
	( new BookingRepository() )->create( array( 'business_id' => 7 ), array( hvacb_item() ) );
	$items = $db->item_rows();
	assert_same( 501, $items[0]['booking_id'], 'the parent insert_id, not a stale value' );
} );

test( 'with no business id supplied the canonical one is used, never a bare literal', function () {
	$db = hvacb_fake_wpdb();
	( new BookingRepository() )->create( array( 'booking_id' => 'HB-2' ), array( hvacb_item() ) );
	$items = $db->item_rows();
	assert_same( \HVACB\Core\BusinessContext::business_id(), $items[0]['business_id'] );
} );

test( 'a successful create commits once and never rolls back', function () {
	$db = hvacb_fake_wpdb();
	( new BookingRepository() )->create( array( 'business_id' => 1 ), array( hvacb_item() ) );
	assert_same( array( 'START TRANSACTION', 'COMMIT' ), $db->statements );
} );

test( 'a failed booking insert rolls back and reports the error', function () {
	$db  = hvacb_fake_wpdb( array( 'fail_on' => 'booking' ) );
	$res = ( new BookingRepository() )->create( array( 'business_id' => 1 ), array( hvacb_item() ) );
	assert_true( $res instanceof WP_Error );
	assert_same( 'booking_create_failed', $res->get_error_code() );
	assert_true( in_array( 'ROLLBACK', $db->statements, true ) );
	assert_false( in_array( 'COMMIT', $db->statements, true ), 'nothing may be committed after a failed insert' );
} );

test( 'a failed item insert rolls back the whole booking', function () {
	$db  = hvacb_fake_wpdb( array( 'fail_on' => 'item' ) );
	$res = ( new BookingRepository() )->create( array( 'business_id' => 1 ), array( hvacb_item() ) );
	assert_true( $res instanceof WP_Error );
	assert_same( 'booking_items_failed', $res->get_error_code() );
	assert_true( in_array( 'ROLLBACK', $db->statements, true ), 'a booking must never be left without its lines' );
} );

test( 'a failed COMMIT issues a ROLLBACK rather than leaving the transaction open', function () {
	$db  = hvacb_fake_wpdb( array( 'fail_on' => 'commit' ) );
	$res = ( new BookingRepository() )->create( array( 'business_id' => 1 ), array( hvacb_item() ) );
	assert_true( $res instanceof WP_Error );
	assert_same( 'booking_commit_failed', $res->get_error_code() );
	assert_same( array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), $db->statements, 'the connection must not be handed on mid-transaction' );
} );

test( 'a failed COMMIT reports the outcome as unknown, so nothing retries blindly', function () {
	hvacb_fake_wpdb( array( 'fail_on' => 'commit' ) );
	$res  = ( new BookingRepository() )->create( array( 'business_id' => 1 ), array( hvacb_item() ) );
	$data = $res->get_error_data();
	assert_same( 'unknown', $data['outcome'], 'a dropped connection may still have committed' );
	assert_true( isset( $data['booking_row_id'] ), 'the id is carried so a caller can check before acting' );
} );

test( 'replace_items writes the parent business id onto every new line', function () {
	$db   = hvacb_fake_wpdb( array( 'row' => array( 'id' => 77, 'business_id' => 7 ) ) );
	$ok   = ( new BookingRepository() )->replace_items( 77, array( hvacb_item( 201 ), hvacb_item( 202 ) ) );
	assert_true( $ok );
	foreach ( $db->item_rows() as $row ) {
		assert_same( 7, $row['business_id'] );
	}
} );

test( 'replace_items refuses a booking with no usable business id', function () {
	hvacb_fake_wpdb( array( 'row' => array( 'id' => 77, 'business_id' => 0 ) ) );
	assert_false( ( new BookingRepository() )->replace_items( 77, array( hvacb_item() ) ) );

	hvacb_fake_wpdb( array( 'row' => null ) );
	assert_false( ( new BookingRepository() )->replace_items( 77, array( hvacb_item() ) ), 'a missing booking has no lines to swap' );
} );

test( 'replace_items rolls back a failed delete and a failed insert', function () {
	$db = hvacb_fake_wpdb( array( 'row' => array( 'id' => 77, 'business_id' => 7 ), 'fail_on' => 'delete' ) );
	assert_false( ( new BookingRepository() )->replace_items( 77, array( hvacb_item() ) ) );
	assert_true( in_array( 'ROLLBACK', $db->statements, true ) );

	$db2 = hvacb_fake_wpdb( array( 'row' => array( 'id' => 77, 'business_id' => 7 ), 'fail_on' => 'item' ) );
	assert_false( ( new BookingRepository() )->replace_items( 77, array( hvacb_item() ) ) );
	assert_true( in_array( 'ROLLBACK', $db2->statements, true ), 'the old lines must come back if the new ones fail' );
} );

test( 'replace_items rolls back when COMMIT fails, and reports failure', function () {
	$db = hvacb_fake_wpdb( array( 'row' => array( 'id' => 77, 'business_id' => 7 ), 'fail_on' => 'commit' ) );
	assert_false( ( new BookingRepository() )->replace_items( 77, array( hvacb_item() ) ) );
	assert_same( array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), $db->statements );
} );

test( 'a successful replace_items commits without rolling back', function () {
	$db = hvacb_fake_wpdb( array( 'row' => array( 'id' => 77, 'business_id' => 7 ) ) );
	assert_true( ( new BookingRepository() )->replace_items( 77, array( hvacb_item() ) ) );
	assert_same( array( 'START TRANSACTION', 'COMMIT' ), $db->statements );
} );
