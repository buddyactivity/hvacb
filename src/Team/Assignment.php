<?php
namespace HVACB\Team;

use HVACB\Booking\BookingRepository;
use HVACB\Core\BusinessConfiguration;
use HVACB\Core\TerminologyRegistry;

defined( 'ABSPATH' ) || exit;

/** Who does a booking: the business's assignment mode, eligibility and the act of assigning. */
final class Assignment {

	const OPTION = 'hvacb_assignment';

	public static function mode(): string {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		if ( isset( $saved['mode'] ) ) {
			return AssignmentRules::normalize( $saved['mode'] );
		}
		$industry = (string) ( BusinessConfiguration::get()['industry'] ?? 'generic' );
		return AssignmentRules::default_for_industry( $industry );
	}

	public static function save_mode( string $mode ): void {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$saved['mode'] = AssignmentRules::normalize( $mode );
		update_option( self::OPTION, $saved, false );
	}

	/** Returning customers go to the team member who looked after them first. Off unless the owner turns it on. */
	public static function keep_usual(): bool {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) && ! empty( $saved['keep_usual'] );
	}

	public static function save_keep_usual( bool $on ): void {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$saved['keep_usual'] = $on ? 1 : 0;
		update_option( self::OPTION, $saved, false );
	}

	/**
	 * The team member who first looked after a customer, found from HVACB's own bookings by VERIFIED email.
	 * HVACB decides this itself, at booking time, so assignment never waits on the CRM. A phone number alone
	 * never identifies a customer.
	 *
	 * @return int team member id, 0 when none
	 */
	public static function first_served_staff( string $email ): int {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) { return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT staff_id FROM {$wpdb->prefix}hvacb_bookings WHERE customer_email = %s AND email_verified = 1 AND is_test = 0 AND status = 'success' AND staff_id IS NOT NULL AND staff_id > 0 ORDER BY id ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL
			$email
		) );
	}

	/**
	 * The usual team member to offer a booking, or 0. Only when the owner turned the option on, the work is
	 * handed out automatically (Automatic, or Customer chooses and left open), and the email is verified.
	 */
	public static function usual_for( string $email, bool $verified ): int {
		if ( ! $verified || ! self::keep_usual() ) { return 0;
		}
		if ( ! in_array( self::mode(), array( AssignmentRules::AUTO, AssignmentRules::CUSTOMER ), true ) ) { return 0;
		}
		return self::first_served_staff( $email );
	}

	/** Customers may always leave the choice open ("first one free"), so a named person is never forced. */
	public static function allows_any_choice(): bool {
		return true;
	}

	/** The business's own word for a team member, singular or plural. */
	public static function word( bool $plural = false ): string {
		return $plural ? TerminologyRegistry::plural( 'staff' ) : TerminologyRegistry::singular( 'staff' );
	}

	/** Staff id => product ids, for members who have restrictions only. */
	public static function restrictions(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT staff_id, product_id FROM {$wpdb->prefix}hvacb_staff_services", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ (int) $r['staff_id'] ][] = (int) $r['product_id'];
		}
		return $out;
	}

	/** @return int[] active team member ids, lowest first */
	public static function active_ids(): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE status = 'active' ORDER BY id" ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Active members able to take every one of the services (all active members when none are given). */
	public static function eligible_ids( array $product_ids = array() ): array {
		$active = self::active_ids();
		return $product_ids ? AssignmentRules::eligible( $active, self::restrictions(), $product_ids ) : $active;
	}

	/** Open jobs per member, for sharing work evenly. */
	public static function load(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT staff_id, COUNT(*) c FROM {$wpdb->prefix}hvacb_bookings WHERE status = 'success' AND staff_id IS NOT NULL AND staff_id > 0 AND fulfilment_status IN ('not_started','in_progress') GROUP BY staff_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ (int) $r['staff_id'] ] = (int) $r['c'];
		}
		return $out;
	}

	/** Candidates to try, best first, for a new booking of these services. A usual team member, if able, goes first. */
	public static function candidates( array $product_ids, int $preferred = 0 ): array {
		return AssignmentRules::prefer( AssignmentRules::order_by_load( self::eligible_ids( $product_ids ), self::load() ), $preferred );
	}

	public static function name( int $staff_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}hvacb_staff WHERE id = %d", $staff_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Does the member already hold an overlapping live booking? */
	public static function is_busy( int $staff_id, array $booking ): bool {
		global $wpdb;
		$from = (string) ( $booking['blocks_from_utc'] ?? '' );
		$to   = (string) ( $booking['blocks_until_utc'] ?? '' );
		if ( '' === $from || '' === $to ) { return false;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM {$wpdb->prefix}hvacb_bookings WHERE status = 'success' AND staff_id = %d AND id <> %d AND fulfilment_status IN ('not_started','in_progress') AND blocks_from_utc < %s AND blocks_until_utc > %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL
			$staff_id, (int) $booking['id'], $to, $from
		) );
	}

	/**
	 * Give a booking to a team member (0 = take it off). Used by the owner, by staff entry and by
	 * automatic assignment. Fires hvacb_booking_staff_assigned for notifications.
	 *
	 * @return true|\WP_Error
	 */
	public static function assign( int $booking_id, int $staff_id, string $source = 'owner' ) {
		global $wpdb;
		$repo    = new BookingRepository();
		$booking = $repo->find( $booking_id );
		if ( ! $booking ) { return new \WP_Error( 'not_found', __( 'Booking not found.', 'hvacb' ) );
		}
		if ( 'success' !== (string) $booking['status'] ) { return new \WP_Error( 'closed', __( 'This booking is closed.', 'hvacb' ) );
		}
		$previous = (int) ( $booking['staff_id'] ?? 0 );
		if ( $previous === $staff_id && 'suggested' !== (string) ( $booking['staff_source'] ?? '' ) ) { return true;
		}

		if ( $staff_id > 0 ) {
			if ( ! in_array( $staff_id, self::active_ids(), true ) ) {
				/* translators: %s: team member word */
				return new \WP_Error( 'inactive', sprintf( __( 'That %s is not active.', 'hvacb' ), strtolower( self::word() ) ) );
			}
			if ( self::is_busy( $staff_id, $booking ) ) {
				/* translators: %s: team member word */
				return new \WP_Error( 'busy', sprintf( __( 'That %s already has a booking at this time.', 'hvacb' ), strtolower( self::word() ) ) );
			}
		}
		$ok = $wpdb->update(
			$wpdb->prefix . 'hvacb_bookings',
			array( 'staff_id' => $staff_id ?: null, 'staff_source' => $staff_id ? $source : null, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $booking_id )
		);
		if ( false === $ok ) { return new \WP_Error( 'db', __( 'Could not save the change.', 'hvacb' ) );
		}

		self::announce( $booking_id, $booking, $staff_id, $source );
		return true;
	}

	/**
	 * A team member takes a booking from the shared queue. Allowed only in the shared queue, only for yourself, and only
	 * while nobody has it. The change is one guarded update, so two people tapping Take at once cannot both win.
	 *
	 * @return true|\WP_Error
	 */
	public static function take( int $booking_id, int $staff_id ) {
		global $wpdb;
		if ( AssignmentRules::SHARED !== self::mode() || $staff_id < 1 || PHP_INT_MAX === $staff_id ) {
			return new \WP_Error( 'not_allowed', __( 'Bookings cannot be taken in this setup.', 'hvacb' ) );
		}
		$booking = ( new BookingRepository() )->find( $booking_id );
		if ( ! $booking ) { return new \WP_Error( 'not_found', __( 'Booking not found.', 'hvacb' ) );
		}
		if ( 'success' !== (string) $booking['status'] ) { return new \WP_Error( 'closed', __( 'This booking is closed.', 'hvacb' ) );
		}
		if ( ! in_array( $staff_id, self::active_ids(), true ) ) {
			return new \WP_Error( 'inactive', __( 'Your team profile is not active.', 'hvacb' ) );
		}
		if ( ! AssignmentRules::is_unassigned( $booking ) ) {
			return new \WP_Error( 'taken', __( 'Someone already has this booking.', 'hvacb' ) );
		}
		if ( self::is_busy( $staff_id, $booking ) ) {
			return new \WP_Error( 'busy', __( 'You already have a booking at this time.', 'hvacb' ) );
		}
		$taken = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}hvacb_bookings SET staff_id = %d, staff_source = 'staff', updated_at = %s WHERE id = %d AND status = 'success' AND (staff_id IS NULL OR staff_id = 0 OR staff_source = 'suggested')", // phpcs:ignore WordPress.DB.PreparedSQL
			$staff_id, current_time( 'mysql', true ), $booking_id
		) );
		if ( 1 !== (int) $taken ) {
			return new \WP_Error( 'taken', __( 'Someone already has this booking.', 'hvacb' ) );
		}
		self::announce( $booking_id, $booking, $staff_id, 'staff' );
		return true;
	}

	/** Record the change and tell the rest of the plugin (notifications, the CRM deal owner). */
	private static function announce( int $booking_id, array $before, int $staff_id, string $source ): void {
		$fresh = ( new BookingRepository() )->find( $booking_id );
		if ( $fresh && class_exists( '\HVACB\Automation\WorkflowEvents' ) ) {
			$who = $staff_id ? self::name( $staff_id ) : '';
			\HVACB\Automation\WorkflowEvents::log(
				$fresh, 'staff_assigned',
				$staff_id ? sprintf( 'Assigned to %s', $who ) : 'Assignment removed',
				$staff_id ? sprintf( 'Assigned to %s (%s).', $who, $source ) : 'The team member was removed from this booking.',
				(string) ( $fresh['updated_at'] ?? '' ) . ':' . (int) $staff_id . ':' . $source
			);
		}
		do_action( 'hvacb_booking_staff_assigned', $fresh ?: $before, (int) ( $before['staff_id'] ?? 0 ), $source );
	}
}
