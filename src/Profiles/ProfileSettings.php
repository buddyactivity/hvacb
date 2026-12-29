<?php
namespace HVACB\Profiles;

use HVACB\Catalogue\BookingConfig;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/**
 * One option: whether profiles are on, and per service whether to ask and what the service already tells us.
 * Mapping is by product and variation id, never by name.
 */
final class ProfileSettings {
	const OPTION = 'hvacb_profiles';
	const ASK    = array( 'optional', 'required', 'none' );

	public static function get(): array {
		$v = get_option( self::OPTION, array() );
		$v = is_array( $v ) ? $v : array();
		return array(
			'enabled' => ! isset( $v['enabled'] ) || ! empty( $v['enabled'] ), 'services' => (array) ( $v['services'] ?? array() ),
			'plan_scope' => 'unit' === ( $v['plan_scope'] ?? '' ) ? 'unit' : 'shared',
			'remind' => ! empty( $v['remind'] ), 'lead_days' => max( 1, min( 90, (int) ( $v['lead_days'] ?? 14 ) ) ),
		);
	}

	/** Change some of the saved settings and keep the rest. */
	public static function update( array $changes ): void {
		$v = get_option( self::OPTION, array() );
		$v = is_array( $v ) ? $v : array();
		update_option( self::OPTION, array_merge( $v, $changes ), false );
	}

	/** Whether this plan's visits stay with one unit ('unit') or may be spent on any of the customer's units ('shared'). The plan's own choice wins; the older business-wide choice is the fallback. */
	public static function plan_scope_for( int $plan_id ): string {
		$v   = get_option( self::OPTION, array() );
		$map = is_array( $v ) && is_array( $v['plan_scopes'] ?? null ) ? $v['plan_scopes'] : array();
		if ( $plan_id > 0 && isset( $map[ $plan_id ] ) ) {
			return 'unit' === $map[ $plan_id ] ? 'unit' : 'shared';
		}
		return self::get()['plan_scope'];
	}

	public static function set_plan_scope( int $plan_id, string $scope ): void {
		if ( $plan_id < 1 ) { return; }
		$v   = get_option( self::OPTION, array() );
		$map = is_array( $v ) && is_array( $v['plan_scopes'] ?? null ) ? $v['plan_scopes'] : array();
		$map[ $plan_id ] = 'unit' === $scope ? 'unit' : 'shared';
		self::update( array( 'plan_scopes' => $map ) );
	}

	/** The active profile type, or null when this business has none or the owner switched it off. */
	public static function type(): ?array {
		return self::get()['enabled'] ? ProfileTypes::for_industry( BusinessContext::type() ) : null;
	}

	public static function ask( int $product ): string {
		$config = BookingConfig::get( $product );
		if ( empty( $config['enabled'] ) ) {
			return 'none';
		}
		$ask = (string) ( self::get()['services'][ $product ]['ask'] ?? 'optional' );
		return in_array( $ask, self::ASK, true ) ? $ask : 'optional';
	}

	/** What booking this option already says about the unit. @return array<string,string> */
	public static function mapped( int $product, int $variant ): array {
		$type = self::type();
		if ( ! $type ) {
			return array();
		}
		$s = (array) ( self::get()['services'][ $product ] ?? array() );
		return ProfileRules::clean( $type, array_merge( (array) ( $s['values'] ?? array() ), (array) ( $s['variants'][ $variant ] ?? array() ) ) );
	}
}
