<?php
namespace HVACB\Growth;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Lifecycle of one reward the customer holds:
 *   pending  - waiting for owner approval (points already held)
 *   issued   - ready; will be applied to the customer's next order
 *   applied  - attached to a booking's order
 *   used     - that order settled
 *   return_pending - owner rejected; myCred points return not confirmed yet
 *   return_verify - myCred result ambiguous; manual verification required
 *   rejected - points return confirmed (or zero-cost reward rejected)
 *   void     - created but the points could not be taken; never usable
 * A cancelled or refunded order sends `applied` back to `issued`.
 */
final class RedemptionState {
	const PENDING  = 'pending';
	const ISSUED   = 'issued';
	const APPLIED  = 'applied';
	const USED     = 'used';
	const REJECTED = 'rejected';
	const RETURN_PENDING = 'return_pending';
	const RETURN_VERIFY = 'return_verify';
	const VOID     = 'void'; // created but the points could not be taken

	private static $allowed = array(
		self::PENDING => array( self::ISSUED, self::RETURN_PENDING, self::VOID ),
		self::ISSUED  => array( self::APPLIED, self::VOID ),
		self::APPLIED => array( self::ISSUED, self::USED ),
		self::USED    => array(),
		self::RETURN_PENDING => array( self::RETURN_VERIFY, self::REJECTED ),
		self::RETURN_VERIFY => array( self::REJECTED ),
		self::REJECTED => array(),
		self::VOID     => array(),
	);

	public static function can( $from, $to ) {
		return in_array( $to, self::$allowed[ $from ] ?? array(), true );
	}
}
