<?php
namespace HVACB\Notifications;

use HVACB\Core\AccessControl;
use HVACB\Core\BusinessContext;
use HVACB\Identity\PortalCustomer;
use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * Resolve individual recipients by authoritative tenant + active WordPress/
 * Bit CRM identity. A guessed email, telephone or guest booking OTP never
 * grants access to a private notification thread.
 */
final class RecipientAccess {
	public static function business_id(): int {
		return (int) BusinessContext::business_id();
	}

	public static function principal_for( int $uid ): ?array {
		if ( ! $uid || ! BusinessContext::configured() ) { return null;
		}
		$user = get_userdata( $uid );
		if ( ! $user ) { return null;
		}
		if ( self::team_user( $user ) ) {
			return array( 'business_id' => self::business_id(), 'user_id' => $uid, 'type' => 'team' );
		}
		if ( PortalCustomer::for_user( $uid ) ) {
			return array( 'business_id' => self::business_id(), 'user_id' => $uid, 'type' => 'customer' );
		}
		return null;
	}

	private static function team_user( \WP_User $user ): bool {
		if ( ! user_can( $user, 'hvacb_manage_bookings' ) ) { return false;
		}
		$roles = (array) $user->roles;
		return (bool) array_intersect( $roles, array(
			AccessControl::STAFF_ROLE, AccessControl::MANAGER_ROLE,
			AccessControl::OWNER_ROLE, 'administrator',
		) );
	}

	/** Access check is re-run at read time, not only when the thread was made. */
	public static function can_read_booking( int $uid, array $booking ): bool {
		$bid = self::business_id();
		if ( $bid < 1 || (int) ( $booking['business_id'] ?? 0 ) !== $bid ||
			! empty( $booking['is_test'] ) ) { return false;
		}
		$principal = self::principal_for( $uid );
		if ( ! $principal ) { return false;
		}
		if ( 'customer' === $principal['type'] ) {
			$customer = PortalCustomer::for_user( $uid );
			return $customer && ! empty( $booking['email_verified'] ) &&
				strtolower( (string) $customer['email'] ) ===
				strtolower( (string) ( $booking['customer_email'] ?? '' ) );
		}
		$user = get_userdata( $uid );
		if ( ! $user ) { return false;
		}
		if ( in_array( AccessControl::STAFF_ROLE, (array) $user->roles, true ) ) {
			global $wpdb;
			$staff = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE wordpress_user_id = %d AND status = 'active' LIMIT 1", $uid
			) );
			if ( $staff < 1 ) { return false;
			}
			if ( $staff === (int) ( $booking['staff_id'] ?? 0 ) ) { return true;
			}
			// Shared queue: a team member may also read a booking nobody has yet. Once someone takes it, everyone
			// else loses access again, so their old alert disappears with it.
			return AssignmentRules::SHARED === Assignment::mode() && AssignmentRules::is_unassigned( $booking );
		}
		return self::team_user( $user );
	}

	/**
	 * Return individually identified team/customer recipients. No global
	 * broadcast and no "recipient_user_id=0" user-visible notifications.
	 */
	public static function for_booking( array $booking, string $event_type ): array {
		$contract = EventRegistry::contract( $event_type );
		if ( ! $contract || ! BusinessContext::configured() ||
			(int) ( $booking['business_id'] ?? 0 ) !== self::business_id() ||
			! empty( $booking['is_test'] ) ) { return array();
		}

		$out = array();
		$aud = $contract['audience'];
		if ( in_array( 'customer', $aud, true ) && ! empty( $booking['email_verified'] ) ) {
			$customer = PortalCustomer::for_email( (string) ( $booking['customer_email'] ?? '' ) );
			if ( $customer && self::can_read_booking( (int) $customer['user_id'], $booking ) ) {
				$out[ (int) $customer['user_id'] ] = 'customer';
			}
		}
		if ( in_array( 'staff', $aud, true ) && ! empty( $booking['staff_id'] ) ) {
			global $wpdb;
			$uid = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT wordpress_user_id FROM {$wpdb->prefix}hvacb_staff WHERE id = %d AND status = 'active' LIMIT 1",
				(int) $booking['staff_id']
			) );
			if ( $uid && self::can_read_booking( $uid, $booking ) ) { $out[ $uid ] = 'team';
			}
		}
		if ( in_array( 'team', $aud, true ) ) {
			$users = get_users( array(
				'role__in' => array( AccessControl::OWNER_ROLE, AccessControl::MANAGER_ROLE, 'administrator' ),
				'fields' => 'all', 'number' => 0,
			) );
			foreach ( $users as $user ) {
				if ( self::can_read_booking( (int) $user->ID, $booking ) ) {
					$out[ (int) $user->ID ] = 'team';
				}
			}
		}
		// Shared queue: everyone who could take the booking, because nobody has it. Not the person who entered it
		// themselves (a walk-in typed at the counter): they already know.
		if ( in_array( 'queue', $aud, true ) && AssignmentRules::SHARED === Assignment::mode() && AssignmentRules::is_unassigned( $booking ) ) {
			global $wpdb;
			$entered_by = (int) ( $booking['created_by'] ?? 0 );
			$members    = $wpdb->get_col( "SELECT wordpress_user_id FROM {$wpdb->prefix}hvacb_staff WHERE status = 'active' AND wordpress_user_id > 0" ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( (array) $members as $member ) {
				$member = (int) $member;
				if ( $member < 1 || $member === $entered_by ) { continue;
				}
				if ( self::can_read_booking( $member, $booking ) ) {
					$out[ $member ] = 'team';
				}
			}
		}
		return $out;
	}
}
