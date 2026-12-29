<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || exit;

/** Plan templates and their scope rows. Cleaning is PlanRules; this class only reads and writes. */
final class PlanStore {

	private static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_' . $name;
	}

	private static function typed( ?array $r ) {
		if ( ! $r ) {
			return null;
		}
		foreach ( array( 'id', 'active', 'quantity', 'validity_value', 'cover_value', 'max_cover_minor', 'rollover_cap', 'late_cancel_return', 'late_cancel_hours', 'renewal_notice_days' ) as $k ) {
			$r[ $k ] = (int) ( $r[ $k ] ?? 0 );
		}
		$data      = json_decode( (string) ( $r['data'] ?? '' ), true );
		$r['visits'] = VisitRules::sanitize( is_array( $data ) ? ( $data['visits'] ?? array() ) : array() );
		$r['redeem'] = RedeemRules::sanitize( is_array( $data ) ? ( $data['redeem'] ?? array() ) : array() );
		$r['subscription_benefits'] = in_array( $data['subscription_benefits'] ?? '', array( 'initial_only', 'each_paid_cycle' ), true ) ? $data['subscription_benefits'] : 'initial_only';
		return $r;
	}

	public static function all( $active_only = false ): array {
		global $wpdb;
		$sql = 'SELECT * FROM ' . self::t( 'plans' ) . ( $active_only ? ' WHERE active = 1' : '' ) . ' ORDER BY name ASC';
		return array_map( array( __CLASS__, 'typed' ), $wpdb->get_results( $sql, ARRAY_A ) ?: array() );
	}

	public static function find( $id ) {
		global $wpdb;
		return self::typed( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'plans' ) . ' WHERE id = %d', absint( $id ) ), ARRAY_A ) );
	}

	/** @return array rows: ref_type, ref_id */
	public static function scope( $plan_id, $role ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT ref_type, ref_id FROM ' . self::t( 'plan_services' ) . ' WHERE plan_id = %d AND role = %s ORDER BY id', absint( $plan_id ), $role ), ARRAY_A ) ?: array();
	}

	/** Active plans that a purchase of this product grants. */
	public static function granted_by( $product_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT p.* FROM ' . self::t( 'plans' ) . ' p JOIN ' . self::t( 'plan_services' ) . " s ON s.plan_id = p.id
			 WHERE p.active = 1 AND s.role = 'grant' AND s.ref_type = 'service' AND s.ref_id = %d", absint( $product_id ) ), ARRAY_A ) ?: array();
		return array_map( array( __CLASS__, 'typed' ), $rows );
	}

	/** Create or update. Scope arrays hold rows of ref_type / ref_id. @return int plan id */
	public static function save( $id, array $clean, array $use, array $grant ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = $clean;
		$row['data'] = wp_json_encode( array( 'visits' => $clean['visits'] ?? VisitRules::defaults(),
			'subscription_benefits' => $clean['subscription_benefits'] ?? 'initial_only',
			'redeem' => RedeemRules::sanitize( $clean['redeem'] ?? array() ) ) );
		unset( $row['visits'], $row['subscription_benefits'], $row['redeem'] );
		$id  = absint( $id );
		$row['slug'] = self::unique_slug( $row['slug'], $id );
		if ( $id ) {
			$row['updated_at'] = $now;
			$wpdb->update( self::t( 'plans' ), $row, array( 'id' => $id ) );
		} else {
			$row['created_at'] = $now;
			$row['updated_at'] = $now;
			$wpdb->insert( self::t( 'plans' ), $row );
			$id = (int) $wpdb->insert_id;
		}
		if ( $id ) {
			$wpdb->delete( self::t( 'plan_services' ), array( 'plan_id' => $id ) );
			foreach ( array( 'use' => $use, 'grant' => $grant ) as $role => $rows ) {
				$seen = array();
				foreach ( $rows as $r ) {
					$type = in_array( $r['ref_type'] ?? '', array( 'service', 'category', 'all' ), true ) ? $r['ref_type'] : '';
					$ref  = 'all' === $type ? 0 : absint( $r['ref_id'] ?? 0 );
					if ( '' === $type || ( 'all' !== $type && ! $ref ) || ( 'grant' === $role && 'service' !== $type ) || isset( $seen[ $type . $ref ] ) ) {
						continue;
					}
					$seen[ $type . $ref ] = 1;
					$wpdb->insert( self::t( 'plan_services' ), array( 'plan_id' => $id, 'role' => $role, 'ref_type' => $type, 'ref_id' => $ref ) );
				}
			}
		}
		return $id;
	}

	private static function unique_slug( $slug, $self_id ): string {
		global $wpdb;
		$base = $slug;
		for ( $i = 2; $i < 50; $i++ ) {
			$taken = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'plans' ) . ' WHERE slug = %s AND id <> %d', $slug, $self_id ) );
			if ( ! $taken ) {
				return $slug;
			}
			$slug = substr( $base, 0, 56 ) . '-' . $i;
		}
		return $slug . '-' . wp_rand( 100, 999 );
	}

	public static function holders( $plan_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'entitlements' ) . ' WHERE plan_id = %d', absint( $plan_id ) ) );
	}

	/** A plan nobody holds can be deleted; otherwise it is only switched off. */
	public static function remove( $plan_id ): bool {
		global $wpdb;
		$plan_id = absint( $plan_id );
		if ( self::holders( $plan_id ) > 0 ) {
			$wpdb->update( self::t( 'plans' ), array( 'active' => 0, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $plan_id ) );
			return false;
		}
		$wpdb->delete( self::t( 'plan_services' ), array( 'plan_id' => $plan_id ) );
		$wpdb->delete( self::t( 'plans' ), array( 'id' => $plan_id ) );
		return true;
	}
}
