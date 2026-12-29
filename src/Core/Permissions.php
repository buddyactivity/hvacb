<?php
/**
 * Which HVACB permissions the Staff and Manager roles hold, as chosen by the business owner.
 *
 * The owner's choices are saved and re-applied after an HVACB update that re-seeds the roles, so an
 * update never quietly hands back a permission the owner took away (or takes one the owner granted).
 * Owner and Administrator always hold everything; a few permissions are locked on because the plugin
 * stops working for that role without them.
 *
 * @package HVACB
 */

namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

final class Permissions {
	const OPTION  = 'hvacb_permissions';
	const APPLIED = 'hvacb_permissions_applied';

	public static function boot(): void {
		// After AccessControl::maybe_upgrade_roles (priority 1).
		add_action( 'init', array( __CLASS__, 'reapply' ), 2 );
	}

	/** Permissions the owner may switch on or off for Staff and Manager: capability => plain label. */
	public static function editable(): array {
		return array(
			'hvacb_manage_customers' => __( 'Customers', 'hvacb' ),
			'hvacb_manage_services'  => __( 'Services and catalogue', 'hvacb' ),
			'hvacb_manage_payments'  => __( 'Payments, refunds and invoices', 'hvacb' ),
			'hvacb_manage_rewards'   => __( 'Rewards and loyalty', 'hvacb' ),
			'hvacb_manage_campaigns' => __( 'Marketing and email campaigns', 'hvacb' ),
			'hvacb_export_data'      => __( 'Export customer data (CSV)', 'hvacb' ),
		);
	}

	/**
	 * Extra permissions offered for Manager only (never Staff) and never on by default.
	 * Giving a reward also has limits the owner sets under Give a reward settings.
	 */
	public static function manager_only(): array {
		return array( 'hvacb_issue_rewards' => __( 'Give rewards to customers (within the limits you set)', 'hvacb' ) );
	}

	/** Every permission the owner can switch for one role. */
	public static function editable_for( string $role ): array {
		return AccessControl::MANAGER_ROLE === $role ? array_merge( self::editable(), self::manager_only() ) : self::editable();
	}

	/** Permissions a role cannot work without; always on. */
	public static function locked( string $role ): array {
		$base = array( 'hvacb_view', 'hvacb_manage', 'hvacb_view_staff', 'hvacb_manage_bookings' );
		return AccessControl::MANAGER_ROLE === $role ? array_merge( $base, array( 'hvacb_manage_staff', 'hvacb_manage_settings' ) ) : $base;
	}

	/** The two roles the owner can change. */
	public static function roles(): array {
		return array(
			AccessControl::STAFF_ROLE   => __( 'Staff', 'hvacb' ),
			AccessControl::MANAGER_ROLE => __( 'Manager', 'hvacb' ),
		);
	}

	/** Out-of-the-box choices. */
	public static function defaults(): array {
		return array(
			AccessControl::STAFF_ROLE   => array( 'hvacb_manage_customers' ),
			AccessControl::MANAGER_ROLE => array_keys( self::editable() ),
		);
	}

	/** What a role holds right now, among the editable permissions. */
	public static function current( string $role ): array {
		$r = get_role( $role );
		if ( ! $r ) {
			return array();
		}
		return array_values( array_filter( array_keys( self::editable_for( $role ) ), static function ( $cap ) use ( $r ) {
			return $r->has_cap( $cap );
		} ) );
	}

	/** Apply a full choice: role => list of editable capabilities that should be on. Returns what was saved. */
	public static function apply( array $matrix ): array {
		$saved = array();
		foreach ( array_keys( self::roles() ) as $role ) {
			$r = get_role( $role );
			if ( ! $r ) {
				continue;
			}
			$allowed = array_keys( self::editable_for( $role ) );
			$want = array_values( array_intersect( $allowed, array_map( 'strval', (array) ( $matrix[ $role ] ?? array() ) ) ) );
			foreach ( $allowed as $cap ) {
				if ( in_array( $cap, $want, true ) ) {
					$r->add_cap( $cap );
				} else {
					$r->remove_cap( $cap );
				}
			}
			foreach ( self::locked( $role ) as $cap ) {
				$r->add_cap( $cap );
			}
			$saved[ $role ] = $want;
		}
		return $saved;
	}

	/** What Staff and Manager hold now, among the editable permissions: role => list. */
	public static function snapshot(): array {
		$out = array();
		foreach ( array_keys( self::roles() ) as $role ) {
			$out[ $role ] = self::current( $role );
		}
		return $out;
	}

	public static function save( array $matrix ): void {
		$before = self::snapshot();
		update_option( self::OPTION, self::apply( $matrix ), false );
		update_option( self::APPLIED, AccessControl::CAPS_VERSION, false );
		AuditLog::record( 'permissions_saved', 'Staff and Manager permissions saved', array( 'before' => $before, 'after' => self::snapshot() ) );
	}

	/** Back to the out-of-the-box choices, and forget the custom choice. */
	public static function reset(): void {
		$before = self::snapshot();
		self::apply( self::defaults() );
		delete_option( self::OPTION );
		delete_option( self::APPLIED );
		AuditLog::record( 'permissions_reset', 'Staff and Manager permissions reset to recommended', array( 'before' => $before, 'after' => self::snapshot() ) );
	}

	/** After a role re-seed, put the owner's saved choice back. Does nothing when nothing was customised. */
	public static function reapply(): void {
		$saved = get_option( self::OPTION, null );
		if ( ! is_array( $saved ) || get_option( self::APPLIED ) === AccessControl::CAPS_VERSION ) {
			return;
		}
		self::apply( $saved );
		update_option( self::APPLIED, AccessControl::CAPS_VERSION, false );
	}
}
