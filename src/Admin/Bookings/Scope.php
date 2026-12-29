<?php
namespace HVACB\Admin\Bookings;

use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * Who sees which bookings: staff only their own, managers and owners everything.
 * In the shared queue a team member also sees the bookings nobody has yet, and can take one.
 */
final class Scope {

	/** 0 = everything; a staff id = only theirs; PHP_INT_MAX = a staff login with no staff record (sees nothing). */
	public static function staff_id(): int {
		if ( ! in_array( 'hvacb_staff', (array) wp_get_current_user()->roles, true ) ) { return 0;
		}
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE wordpress_user_id = %d AND status = 'active' LIMIT 1", get_current_user_id()
		) );
		return $id ?: PHP_INT_MAX;
	}

	/** Is this login an active team member (not a manager or owner, and not a staff login with no team record)? */
	public static function is_team_member(): bool {
		$id = self::staff_id();
		return $id > 0 && PHP_INT_MAX !== $id;
	}

	/** The shared queue is on and this login is a team member: unassigned bookings are theirs to see and take. */
	public static function shares_queue(): bool {
		return self::is_team_member() && AssignmentRules::SHARED === Assignment::mode();
	}

	public static function can_see( array $booking ): bool {
		$scope = self::staff_id();
		if ( 0 === $scope || (int) $booking['staff_id'] === $scope ) { return true;
		}
		return self::shares_queue() && AssignmentRules::is_unassigned( $booking );
	}

	public static function list_url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => 'hvacb' ), $args ), admin_url( 'admin.php' ) );
	}

	public static function detail_url( int $id ): string {
		return add_query_arg( array( 'page' => 'hvacb', 'booking' => $id ), admin_url( 'admin.php' ) );
	}
}
