<?php
namespace HVACB\Profiles;

use HVACB\Database\Installer;
use HVACB\Plans\EntitlementStore;
use HVACB\Plans\EntitlementRules;
use HVACB\Plans\PlanStore;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's choice: plan visits shared across a customer's units (default), or kept to one unit.
 * A plan is tied to the unit of its first visit that was not given back. If that unit is retired
 * (replaced), the plan is free to tie to the next one. Staff bookings are not limited.
 */
final class PlanUnit {

	/** Whether this plan's visits are kept to one unit. Each plan decides for itself. */
	public static function active( int $plan_id = 0 ): bool {
		return (bool) ProfileSettings::type() && 'unit' === ProfileSettings::plan_scope_for( $plan_id );
	}

	/** Whether the plan can be spent on this product. */
	public static function covers( int $plan_id, int $product_id ): bool {
		$terms = wp_get_object_terms( $product_id, 'product-categories', array( 'fields' => 'ids' ) );
		return EntitlementRules::scope_matches( PlanStore::scope( $plan_id, 'use' ), $product_id, is_array( $terms ) ? $terms : array() );
	}

	/** The unit a plan is tied to, 0 when none yet. A unit of a service the plan does not cover never counts. */
	public static function bound( int $entitlement ): int {
		global $wpdb;
		$ledger = $wpdb->prefix . 'hvacb_entitlement_ledger';
		$e      = EntitlementStore::find( $entitlement );
		if ( ! $e ) {
			return 0;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT v.profile_id, v.product_id FROM {$ledger} l JOIN " . Installer::table( 'profile_visits' ) . ' v ON v.booking_id = l.booking_id JOIN ' . Installer::table( 'service_profiles' ) . " p ON p.id = v.profile_id AND p.status = 'active' "
			. "WHERE l.entitlement_id = %d AND l.reason = 'use' AND NOT EXISTS (SELECT 1 FROM {$ledger} r WHERE r.entitlement_id = l.entitlement_id AND r.booking_id = l.booking_id AND r.reason = 'reversal' AND r.delta > 0) ORDER BY l.id, v.id LIMIT 200", $entitlement // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
		), ARRAY_A ) ?: array();
		foreach ( $rows as $row ) {
			if ( self::covers( (int) $e['plan_id'], (int) $row['product_id'] ) ) {
				return (int) $row['profile_id'];
			}
		}
		return 0;
	}

	/** A line for the plan list in the booking sheet, or ''. */
	public static function term( int $entitlement ): string {
		$e = EntitlementStore::find( $entitlement );
		if ( ! $e || ! self::active( (int) $e['plan_id'] ) ) {
			return '';
		}
		$type = ProfileSettings::type();
		$p    = ProfileStore::find( self::bound( $entitlement ) );
		return $p
			/* translators: %s: unit name */
			? sprintf( __( 'Visits from this plan are for: %s', 'hvacb' ), ProfileRules::name( $type, (string) $p['label'], ProfileRules::flat( $p['values'] ) ) )
			/* translators: %s: AC, vehicle or pet */
			: sprintf( __( 'All visits from this plan are for one %s.', 'hvacb' ), $type['noun'] );
	}

	/**
	 * Refuse a customer booking that would spend this plan on another unit. Only judged while a booking
	 * is being made (that is when the unit choices are known). @return true|\WP_Error
	 *
	 * @param array[] $lines Only the lines the plan covers.
	 */
	public static function check( array $e, array $lines, bool $staff ) {
		$choices = Profiles::pending();
		if ( $staff || null === $choices || ! self::active( (int) ( $e['plan_id'] ?? 0 ) ) ) {
			return true;
		}
		$type = ProfileSettings::type();
		$used = array();
		foreach ( ProfileService::slots( $lines ) as $key => $slot ) {
			$c      = (array) ( $choices[ $key ] ?? array() );
			$used[] = array( 'id' => (int) ( $c['id'] ?? 0 ), 'new' => ! empty( $c['new'] ) );
		}
		$owned = array_map( 'intval', array_column( ProfileStore::owned( (string) ( $e['customer_email'] ?? '' ), $type['key'] ), 'id' ) );
		$why   = ProfileRules::plan_unit( self::bound( (int) $e['id'] ), $used, $owned );
		if ( '' === $why ) {
			return true;
		}
		$noun = $type['noun'];
		$say  = array(
			/* translators: %s: AC, vehicle or pet */
			'one_unit'   => sprintf( __( 'This plan is for one %s. Book that one on its own to use the plan.', 'hvacb' ), $noun ),
			/* translators: %s: AC, vehicle or pet */
			'other_unit' => sprintf( __( 'This plan belongs to another %s. Choose that one, or book without the plan.', 'hvacb' ), $noun ),
			/* translators: %s: AC, vehicle or pet */
			'choose'     => sprintf( __( 'Choose which %s this booking is for before using the plan.', 'hvacb' ), $noun ),
		);
		return new \WP_Error( 'plan_other_unit', $say[ $why ] );
	}
}
