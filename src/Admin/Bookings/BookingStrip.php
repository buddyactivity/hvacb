<?php
namespace HVACB\Admin\Bookings;

use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * The top of the single booking page: who placed the booking, the job strip
 * (service, service date, customer's address, technician) and the customer's earlier bookings.
 * Display only. Every action keeps its own handler in BookingActions.
 */
final class BookingStrip {

	/** "Booked online by the customer", "Booked by Meera (team)" or "Entered by the team", and when. Returns escaped html. */
	public static function booked_by( array $b ): string {
		$by  = (int) ( $b['created_by'] ?? 0 );
		$who = '';
		if ( $by > 0 ) {
			$u   = get_userdata( $by );
			$who = $u ? (string) $u->display_name : '';
		}
		$src = (string) ( $b['source'] ?? '' );
		if ( '' !== $who ) {
			/* translators: %s: team member name */
			$label = sprintf( __( 'Booked by %s (team)', 'hvacb' ), $who );
		} elseif ( 'online' === $src ) {
			$label = __( 'Booked online by the customer', 'hvacb' );
		} elseif ( 'scheduled' === (string) ( $b['booking_mode'] ?? '' ) ) {
			$label = __( 'Entered by the team', 'hvacb' );
		} else {
			$label = __( 'Walk-in customer', 'hvacb' );
		}
		/* translators: %s: date and time the booking was made */
		$when = sprintf( __( 'on %s', 'hvacb' ), get_date_from_gmt( (string) $b['created_at'], 'j M Y, g:i a' ) );
		return '<strong>' . esc_html( $label ) . '</strong> ' . esc_html( $when );
	}



	private static function ordinal( int $n ): string {
		$words = array( 1 => __( '1st', 'hvacb' ), 2 => __( '2nd', 'hvacb' ), 3 => __( '3rd', 'hvacb' ) );
		/* translators: %d: number */
		return $words[ $n ] ?? sprintf( __( '%dth', 'hvacb' ), $n );
	}

	/** "3rd booking, 2 earlier": opens a short list of the customer's earlier bookings, each linking to its page. */
	public static function earlier( array $b ): void {
		$email = strtolower( trim( (string) ( $b['customer_email'] ?? '' ) ) );
		if ( '' === $email ) {
			return;
		}
		global $wpdb;
		$t     = $wpdb->prefix . 'hvacb_bookings';
		$where = "business_id = %d AND LOWER(customer_email) = %s AND status = 'success' AND id <> %d AND created_at < %s";
		$args  = array( (int) $b['business_id'], $email, (int) $b['id'], (string) $b['created_at'] );
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$where}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and fixed clause
		echo '<div class="hvacb-card hvacb-bp-earlier"><h2>' . esc_html__( 'Customer history', 'hvacb' ) . '</h2>';
		if ( 0 === $count ) {
			echo '<p class="hvacb-bp-cline">' . esc_html__( 'First booking with you.', 'hvacb' ) . '</p></div>';
			return;
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$where} ORDER BY created_at DESC LIMIT 15", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		/* translators: 1: ordinal such as 3rd, 2: number of earlier bookings */
		$sum = sprintf( _n( '%1$s booking, %2$d earlier', '%1$s booking, %2$d earlier', $count, 'hvacb' ), self::ordinal( $count + 1 ), $count );
		$seen = array_values( array_filter( $rows, static function ( $r ) { return Scope::can_see( $r ); } ) );
		$note = self::last_notes( array_map( static function ( $r ) { return (int) $r['id']; }, $seen ), (int) $b['business_id'] );
		echo '<details class="hvacb-bp-earlier-list"><summary>' . esc_html( $sum ) . '</summary><ul>';
		foreach ( $rows as $r ) {
			if ( ! Scope::can_see( $r ) ) {
				continue;
			}
			list( $life, $tone ) = \HVACB\Booking\BookingStatus::lifecycle( $r );
			$day = ! empty( $r['appointment_date'] ) ? date_i18n( 'j M Y', strtotime( (string) $r['appointment_date'] ) ) : get_date_from_gmt( (string) $r['created_at'], 'j M Y' );
			echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=hvacb&booking=' . (int) $r['id'] ) ) . '"><strong>' . esc_html( $day ) . '</strong> <span>' . esc_html( (string) $r['booking_id'] ) . '</span></a> ' . BookingDetail::badge( $life, $tone ); // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes
			if ( ! empty( $note[ (int) $r['id'] ] ) ) {
				echo '<span class="hvacb-bp-enote">' . esc_html( $note[ (int) $r['id'] ] ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul></details></div>';
	}

	/** The newest staff note of each booking, shortened, so what was written last time is seen without opening it. Saved-unit summaries are left out. */
	private static function last_notes( array $ids, int $business ): array {
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT booking_id, message FROM ' . $wpdb->prefix . "hvacb_booking_activity WHERE business_id = %d AND event_type = 'booking_internal_note' AND (dedupe_key IS NULL OR dedupe_key NOT LIKE 'unit-details:%%') AND booking_id IN ($in) ORDER BY id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
			array_merge( array( $business ), $ids )
		), ARRAY_A );
		$out = array();
		foreach ( $rows as $r ) {
			$out += array( (int) $r['booking_id'] => wp_trim_words( (string) $r['message'], 24 ) );
		}
		return $out;
	}

}
