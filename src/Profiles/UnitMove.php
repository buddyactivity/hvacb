<?php
namespace HVACB\Profiles;

use HVACB\Booking\BookingRules;
use HVACB\Core\BusinessContext;
use HVACB\Database\Installer;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Staff corrections to saved units: merge two entries of one customer that are the same unit, or move a
 * unit to another customer (a sold home or vehicle). Nothing is deleted: a merged unit is kept, marked
 * "merged", and its visits are pointed at the unit that remains.
 */
final class UnitMove {

	/** Why this merge is not allowed, '' when it is. Both units must be active, of one customer and one type. */
	public static function check_merge( array $keep, array $drop ): string {
		if ( (int) $keep['id'] === (int) $drop['id'] ) {
			return 'same';
		}
		if ( 'active' !== (string) $keep['status'] || 'active' !== (string) $drop['status'] ) {
			return 'inactive';
		}
		if ( $keep['type'] !== $drop['type'] ) {
			return 'type';
		}
		return 0 === strcasecmp( (string) $keep['owner_email'], (string) $drop['owner_email'] ) ? '' : 'owner';
	}

	/** Why this move is not allowed, '' when it is. A real email address is needed so the new owner can find it. */
	public static function check_move( array $unit, string $email ): string {
		$email = strtolower( trim( $email ) );
		if ( 'active' !== (string) $unit['status'] ) {
			return 'inactive';
		}
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || BookingRules::is_sentinel( $email ) ) {
			return 'email';
		}
		return 0 === strcasecmp( $email, (string) $unit['owner_email'] ) ? 'same' : '';
	}

	/** Merge $drop into $keep. The remaining unit keeps its own values and gains what only the other one had. */
	public static function merge( int $keep_id, int $drop_id ): bool {
		global $wpdb;
		$keep = ProfileStore::find( $keep_id );
		$drop = ProfileStore::find( $drop_id );
		if ( ! $keep || ! $drop || '' !== self::check_merge( $keep, $drop ) ) {
			return false;
		}
		$values = ProfileRules::absorb( $drop['values'], $keep['values'] ); // the kept unit's own values win
		ProfileStore::update( $keep_id, array( 'values' => $values, 'label' => '' !== (string) $keep['label'] ? $keep['label'] : $drop['label'] ) );
		$wpdb->update( Installer::table( 'profile_visits' ), array( 'profile_id' => $keep_id ), array( 'profile_id' => $drop_id, 'business_id' => BusinessContext::business_id() ) );
		ProfileStore::update( $drop_id, array( 'status' => 'merged' ) );
		return true;
	}

	/** Give a unit to another customer. Its past visits stay on the bookings they belong to. */
	public static function move( int $id, string $email ): bool {
		$unit = ProfileStore::find( $id );
		if ( ! $unit || '' !== self::check_move( $unit, $email ) ) {
			return false;
		}
		ProfileStore::update( $id, array( 'owner_email' => strtolower( trim( $email ) ) ) );
		return true;
	}
}
