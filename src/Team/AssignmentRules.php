<?php
namespace HVACB\Team;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure rules for who may do a job and who gets it. No WordPress, no database. */
final class AssignmentRules {

	/**
	 * SHARED is the shared queue: bookings are not given to anyone, the whole team sees the ones nobody has, and a
	 * team member can take one. A booking with nobody assigned is a normal state in every mode.
	 */
	const SHARED = 'shared', AUTO = 'auto', CUSTOMER = 'customer', OWNER = 'owner';

	/** The shared queue's old name ("Not used"). Kept so older code and saved settings keep working. */
	const NONE = self::SHARED;

	public static function modes(): array {
		return array( self::SHARED, self::AUTO, self::CUSTOMER, self::OWNER );
	}

	public static function normalize( $mode, string $fallback = self::AUTO ): string {
		$mode = (string) $mode;
		if ( 'none' === $mode ) {
			return self::SHARED; // saved before the shared queue was named
		}
		return in_array( $mode, self::modes(), true ) ? $mode : $fallback;
	}

	/** Where each kind of business starts; the owner can change it. */
	public static function default_for_industry( string $industry ): string {
		$shared   = array( 'restaurant', 'cafe', 'retail', 'hotel' );
		$customer = array( 'salon', 'pet-services', 'pet-clinic', 'lawyer', 'driving-school', 'photographer' );
		$owner    = array( 'real-estate' );
		if ( in_array( $industry, $shared, true ) ) { return self::SHARED;
		}
		if ( in_array( $industry, $customer, true ) ) { return self::CUSTOMER;
		}
		if ( in_array( $industry, $owner, true ) ) { return self::OWNER;
		}
		return self::AUTO;
	}

	/**
	 * Team members able to do every one of the given services.
	 * A member with no service rows can do anything.
	 *
	 * @param int[]   $staff_ids
	 * @param array   $restrictions staff_id => int[] product ids (absent or empty = all services)
	 * @param int[]   $product_ids
	 * @return int[]
	 */
	public static function eligible( array $staff_ids, array $restrictions, array $product_ids ): array {
		$product_ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
		$out         = array();
		foreach ( $staff_ids as $sid ) {
			$sid  = (int) $sid;
			$rows = array_map( 'intval', (array) ( $restrictions[ $sid ] ?? array() ) );
			if ( ! $rows || ! array_diff( $product_ids, $rows ) ) {
				$out[] = $sid;
			}
		}
		return $out;
	}

	/** Least busy first, the lowest id breaking ties. @param array $load staff_id => open jobs */
	public static function order_by_load( array $ids, array $load ): array {
		$ids = array_map( 'intval', $ids );
		usort( $ids, static function ( $a, $b ) use ( $load ) {
			$la = (int) ( $load[ $a ] ?? 0 );
			$lb = (int) ( $load[ $b ] ?? 0 );
			return $la === $lb ? $a <=> $b : $la <=> $lb;
		} );
		return $ids;
	}

	/**
	 * Put a customer's usual team member first, but only if they are already among the candidates
	 * (active, able to do the service). Anyone else keeps their order, so when the usual person is
	 * busy the next candidate is tried exactly as before.
	 *
	 * @param int[] $ids       candidates, best first
	 * @param int   $preferred the usual team member, 0 = none
	 * @return int[]
	 */
	public static function prefer( array $ids, int $preferred ): array {
		$ids = array_map( 'intval', $ids );
		$at  = $preferred > 0 ? array_search( $preferred, $ids, true ) : false;
		if ( false === $at ) {
			return array_values( $ids );
		}
		unset( $ids[ $at ] );
		array_unshift( $ids, $preferred );
		return array_values( $ids );
	}

	/**
	 * Has nobody taken this booking yet? No team member, or only a suggested one (a slot held until someone
	 * is assigned).
	 */
	public static function is_unassigned( array $booking ): bool {
		return (int) ( $booking['staff_id'] ?? 0 ) < 1 || 'suggested' === (string) ( $booking['staff_source'] ?? '' );
	}


	/** How the team member on a booking was chosen: customer | auto | owner | staff. */
	public static function source( string $mode, bool $by_staff_entry, bool $chosen ): string {
		if ( $by_staff_entry ) { return 'staff';
		}
		if ( self::CUSTOMER === $mode && $chosen ) { return 'customer';
		}
		return self::OWNER === $mode ? 'owner' : 'auto';
	}
}
