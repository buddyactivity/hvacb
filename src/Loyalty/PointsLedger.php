<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** The points ledger contract. myCred is the production implementation. */
interface PointsLedger {
	public function balance( $user_id );
	/** @return bool true when the entry was written (or already existed for this reference) */
	public function subtract( $user_id, $points, $reference, $ref_id, $note );
	/** True when an entry with this reference and ref id already exists (idempotency). */
	public function has_entry( $user_id, $reference, $ref_id );
	public function add( $user_id, $points, $reference, $ref_id, $note );
}
