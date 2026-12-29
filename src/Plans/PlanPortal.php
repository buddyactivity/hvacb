<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** What a customer sees of a plan on their own page: plain words, no internal codes, no staff notes. Pure. */
final class PlanPortal {

	public static function status_label( string $live ): string {
		$map = array(
			'active'        => __( 'Active', 'hvacb' ),
			'pending_start' => __( 'Starts at your first booking', 'hvacb' ),
			'exhausted'     => __( 'All used', 'hvacb' ),
			'expired'       => __( 'Ended', 'hvacb' ),
			'cancelled'     => __( 'Cancelled', 'hvacb' ),
		);
		return $map[ $live ] ?? '';
	}

	public static function history_label( string $reason, int $delta ): string {
		switch ( $reason ) {
			case 'grant':
				return __( 'Added', 'hvacb' );
			case 'use':
				return __( 'Used on a booking', 'hvacb' );
			case 'reversal':
				return $delta > 0 ? __( 'Returned after a cancellation', 'hvacb' ) : __( 'Kept after a late cancellation', 'hvacb' );
			case 'expiry':
				return __( 'Ended unused', 'hvacb' );
			case 'rollover':
				return __( 'Carried over', 'hvacb' );
			case 'override':
				return __( 'Extra use allowed', 'hvacb' );
			case 'extend':
				return __( 'End date extended', 'hvacb' );
		}
		return $delta >= 0 ? __( 'Added by us', 'hvacb' ) : __( 'Adjusted by us', 'hvacb' );
	}

	/**
	 * @param array $view    entitlement view: live, balance, granted_units, expires_on, rules{name}, unit
	 * @param array $ledger  newest first: delta, reason, created_at (UTC)
	 * @param array $next    null or {due, overdue}
	 * @param string $unit   already-chosen unit word
	 * @return array
	 */
	public static function card( array $view, array $ledger, $next, string $unit, string $expires_text ): array {
		$history = array();
		foreach ( array_slice( $ledger, 0, 6 ) as $r ) {
			$delta = (int) $r['delta'];
			if ( 0 === $delta && 'extend' !== $r['reason'] && 'reversal' !== $r['reason'] ) {
				continue;
			}
			$history[] = array( 'when' => substr( (string) $r['created_at'], 0, 10 ), 'label' => self::history_label( (string) $r['reason'], $delta ), 'delta' => $delta );
		}
		return array(
			'name'     => (string) ( $view['rules']['name'] ?? '' ),
			'status'   => self::status_label( (string) $view['live'] ),
			'live'     => (string) $view['live'],
			'left'     => max( 0, (int) $view['balance'] ),
			'granted'  => (int) $view['granted_units'],
			'unit'     => $unit,
			'ends'     => $expires_text,
			'next_due' => $next ? (string) $next['due'] : '',
			'overdue'  => $next ? (bool) $next['overdue'] : false,
			'history'  => $history,
		);
	}
}
