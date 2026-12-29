<?php
namespace HVACB\Team;

use HVACB\Database\Installer;

defined( 'ABSPATH' ) || exit;

/** Team members, their weekly hours and their time off. */
final class TeamStore {
	public static function all(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT id, name, status, wordpress_user_id FROM ' . Installer::table( 'staff' ) . ' ORDER BY status ASC, name ASC', ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function find( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, status, wordpress_user_id FROM ' . Installer::table( 'staff' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	/** The member linked to a login, or null. */
	public static function for_user( int $user_id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, status, wordpress_user_id FROM ' . Installer::table( 'staff' ) . ' WHERE wordpress_user_id = %d LIMIT 1', $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	/** Create (id 0) or update a member. A login can be linked to one member only. */
	public static function save( int $id, string $name, string $status, int $user_id ) {
		global $wpdb;
		$name = mb_substr( trim( $name ), 0, 191 );
		if ( '' === $name ) {
			return new \WP_Error( 'name', __( 'Give the team member a name.', 'hvacb' ) );
		}
		if ( $user_id ) {
			$other = self::for_user( $user_id );
			if ( $other && (int) $other['id'] !== $id ) {
				return new \WP_Error( 'linked', __( 'That login already belongs to another team member.', 'hvacb' ) );
			}
		}
		$now  = current_time( 'mysql', true );
		$data = array( 'name' => $name, 'status' => TeamRules::status( $status ), 'wordpress_user_id' => $user_id ?: null, 'updated_at' => $now );
		if ( $id ) {
			$wpdb->update( Installer::table( 'staff' ), $data, array( 'id' => $id ) );
			self::list_as_crm_owner( $user_id );
			return $id;
		}
		// Stamped explicitly: Reputation\Cases looks a team member up by id AND business_id,
		// so a staff row left on the column's `DEFAULT 1` is invisible on any other business.
		$wpdb->insert( Installer::table( 'staff' ), $data + array( 'business_id' => \HVACB\Core\BusinessContext::business_id(), 'created_at' => $now ) );
		$id = (int) $wpdb->insert_id;
		self::save_week( $id, TeamRules::default_week() );
		self::list_as_crm_owner( $user_id );
		return $id;
	}

	/**
	 * A linked login becomes a choice in Bit CRM's Owner list. This grants no CRM access; it only lists them.
	 * Guarded: a Bit CRM problem must never stop a team member being saved.
	 */
	private static function list_as_crm_owner( int $user_id ): void {
		if ( $user_id < 1 ) {
			return;
		}
		try {
			\HVACB\Integrations\BitCRM\BitCRMOwnerGateway::make_assignable( $user_id );
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] Could not list the team member as a Bit CRM owner: ' . $e->getMessage() );
		}
	}

	public static function week( int $id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day_of_week, start_time, end_time FROM ' . Installer::table( 'staff_schedule' ) . ' WHERE staff_id = %d ORDER BY day_of_week, start_time', $id ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['day_of_week'] ][] = array( substr( $r['start_time'], 0, 5 ), substr( $r['end_time'], 0, 5 ) );
		}
		return $out;
	}

	/** Replace the weekly hours with already-cleaned windows. */
	public static function save_week( int $id, array $week ): void {
		global $wpdb;
		$t = Installer::table( 'staff_schedule' );
		$wpdb->delete( $t, array( 'staff_id' => $id ) );
		foreach ( $week as $day => $windows ) {
			foreach ( $windows as $w ) {
				$wpdb->insert( $t, array( 'staff_id' => $id, 'day_of_week' => (int) $day, 'start_time' => $w[0] . ':00', 'end_time' => $w[1] . ':00' ) );
			}
		}
	}

	/** Upcoming time off and extra hours, soonest first. */
	public static function time_off( int $id, string $from ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT id, on_date, kind, start_time, end_time, note FROM ' . Installer::table( 'staff_time_off' ) . ' WHERE staff_id = %d AND on_date >= %s ORDER BY on_date, start_time LIMIT 100', $id, $from ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function add_time_off( int $id, array $row ): void {
		global $wpdb;
		$wpdb->insert( Installer::table( 'staff_time_off' ), array(
			'staff_id' => $id, 'on_date' => $row['on_date'], 'kind' => $row['kind'], 'start_time' => $row['start_time'] ? $row['start_time'] . ':00' : null,
			'end_time' => $row['end_time'] ? $row['end_time'] . ':00' : null, 'note' => $row['note'], 'created_at' => current_time( 'mysql', true ),
		) );
	}

	public static function delete_time_off( int $staff_id, int $row_id ): void {
		global $wpdb;
		$wpdb->delete( Installer::table( 'staff_time_off' ), array( 'id' => $row_id, 'staff_id' => $staff_id ) );
	}

	/** Bookings still ahead for a member (so switching them off can warn). */
	public static function upcoming_count( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Installer::table( 'bookings' ) . " WHERE staff_id = %d AND starts_at_utc >= %s AND is_test = 0 AND cancelled_at IS NULL AND status NOT IN ('failed','cancelled','completed')", $id, gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
