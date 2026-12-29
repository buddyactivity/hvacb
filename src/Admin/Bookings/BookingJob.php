<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\LifecycleRules;
use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * The "Job" card: when, where, type and the actual service, plus the reschedule form behind its header button.
 * Display only; rescheduling keeps its own handler in BookingActions.
 */
final class BookingJob {

	public static function render( array $b, array $lines = array() ): void {
		echo '<section id="hvacb-job" class="hvacb-card" aria-labelledby="hvacb-job-h"><div class="hvacb-bp-cardhead"><h2 id="hvacb-job-h">' . esc_html__( 'Job', 'hvacb' ) . '</h2></div>';
		echo '<div class="hvacb-bp-facts">';
		self::fact( __( 'Service', 'hvacb' ), self::service( $b, $lines ) );
		$when = self::when( $b );
		$act  = self::actual( $b );
		if ( in_array( (string) ( $b['fulfilment_status'] ?? '' ), array( 'completed', 'in_progress', 'no_show' ), true ) ) {
			$when[1] = ( '' !== $when[1] ? $when[1] . '<br>' : '' ) . wp_strip_all_tags( $act[0] ) . ( '' !== $act[1] ? ', ' . $act[1] : '' );
		}
		self::fact( __( 'Service date', 'hvacb' ), $when );
		self::fact( __( "Customer's address", 'hvacb' ), self::where( $b ) );
		self::fact( Assignment::word(), self::technician( $b ) );
		echo '</div>';
		if ( 'success' === (string) $b['status'] && AssignmentRules::NONE !== Assignment::mode() && empty( $b['is_enquiry'] )
			&& AssignmentRules::is_unassigned( $b ) && Scope::shares_queue() ) {
			echo '<p class="hvacb-bp-take"><a class="button button-primary" href="' . esc_url( BookingActions::link( (int) $b['id'], 'take' ) ) . '">' . esc_html__( 'Take this booking', 'hvacb' ) . '</a></p>';
		}
		$ctx = array( 'today' => current_time( 'Y-m-d' ), 'local_now' => current_time( 'Y-m-d H:i' ), 'now' => '' );
		if ( in_array( 'reschedule', LifecycleRules::available( $b, $ctx ), true ) ) {
			echo '<details class="hvacb-bp-panel" id="hvacb-resched"><summary><strong>' . esc_html__( 'Reschedule', 'hvacb' ) . '</strong></summary>';
			BookingDetail::reschedule_form( $b );
			echo '</details>';
		}
		echo '</section>';
	}

	private static function fact( string $label, array $v ): void {
		echo '<div class="hvacb-bp-fact"><span>' . esc_html( $label ) . '</span>' . $v[0] . ( '' !== $v[1] ? '<em>' . $v[1] . '</em>' : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- both parts are escaped by the callers
	}

	/** @return array{0:string,1:string} main html, sub html (both escaped) */
	private static function when( array $b ): array {
		if ( empty( $b['appointment_date'] ) ) {
			return array( '<strong>' . esc_html__( 'Immediate service', 'hvacb' ) . '</strong>', esc_html__( 'No appointment', 'hvacb' ) );
		}
		$time = substr( (string) $b['appointment_start_time'], 0, 5 ) . ' - ' . substr( (string) $b['appointment_end_time'], 0, 5 );
		return array( '<strong>' . esc_html( date_i18n( 'D, j M Y', strtotime( (string) $b['appointment_date'] ) ) ) . '</strong>', esc_html( $time ) );
	}

	private static function where( array $b ): array {
		if ( 'customer' !== (string) $b['service_location'] ) {
			return array( '<strong>' . esc_html__( 'At our location', 'hvacb' ) . '</strong>', '' );
		}
		$a     = json_decode( (string) ( $b['service_address'] ?? '' ), true );
		$parts = array();
		foreach ( array( 'address_line1', 'address_line2', 'city', 'state', 'postal_code', 'country' ) as $f ) {
			if ( is_array( $a ) && '' !== trim( (string) ( $a[ $f ] ?? '' ) ) ) {
				$parts[] = trim( (string) $a[ $f ] );
			}
		}
		if ( ! $parts ) {
			return array( '<strong>' . esc_html__( "At the customer's address", 'hvacb' ) . '</strong>', esc_html__( 'No address was saved for this visit.', 'hvacb' ) );
		}
		$addr = implode( ', ', $parts );
		// Line 1: street and city. Line 2: everything after the city (state, postcode, country).
		$city  = is_array( $a ) ? trim( (string) ( $a['city'] ?? '' ) ) : '';
		$first = $addr;
		$rest  = '';
		if ( '' !== $city ) {
			$pos = array_search( $city, $parts, true );
			if ( false !== $pos ) {
				$first = implode( ', ', array_slice( $parts, 0, $pos ) );
				$rest  = implode( ', ', array_slice( $parts, $pos ) );
				if ( '' !== $first ) {
					$first .= ',';
				}
			}
		}
		$btns = '<span class="hvacb-bp-addr-btns"><a class="button sm" href="' . esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $addr ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open map', 'hvacb' ) . '</a>'
			. '<button type="button" class="button sm" data-bp-copy="' . esc_attr( $addr ) . '">' . esc_html__( 'Copy', 'hvacb' ) . '</button></span>';
		return array( '<strong>' . esc_html( $first ) . ( '' !== $rest ? '<br>' . esc_html( $rest ) : '' ) . '</strong>', $btns );
	}

	/** @return array{0:string,1:string} the first item's name (and how many more), then the visit type. */
	private static function service( array $b, array $lines ): array {
		$name = ! empty( $lines[0] ) ? (string) ( $lines[0]['product_name'] ?? '' ) : '';
		if ( '' !== $name && count( $lines ) > 1 ) {
			$name .= ' +' . ( count( $lines ) - 1 );
		}
		$main = self::type( $b );
		return array( '<strong>' . esc_html( '' !== $name ? $name : wp_strip_all_tags( $main[0] ) ) . '</strong>', '' !== $name ? $main[0] : '' );
	}

	/** @return array{0:string,1:string} */
	private static function technician( array $b ): array {
		$staff = (int) ( $b['staff_id'] ?? 0 );
		if ( AssignmentRules::NONE === Assignment::mode() || ! empty( $b['is_enquiry'] ) ) {
			return array( '<strong>' . esc_html__( 'Chosen after approval', 'hvacb' ) . '</strong>', '' );
		}
		if ( $staff <= 0 ) {
			return array( '<strong>' . esc_html__( 'Not assigned yet', 'hvacb' ) . '</strong>', '' );
		}
		$sugg = 'suggested' === (string) ( $b['staff_source'] ?? '' );
		return array( '<strong>' . esc_html( Assignment::name( $staff ) . ( $sugg ? ' (' . __( 'suggested', 'hvacb' ) . ')' : '' ) ) . '</strong>', '' );
	}

	private static function type( array $b ): array {
		$main = ! empty( $b['is_enquiry'] ) ? __( 'Enquiry, quotation first', 'hvacb' ) : ( 'scheduled' === (string) ( $b['booking_mode'] ?? '' ) ? __( 'Scheduled visit', 'hvacb' ) : __( 'Immediate service', 'hvacb' ) );
		return array( '<strong>' . esc_html( $main ) . '</strong>', '' );
	}

	private static function actual( array $b ): array {
		$f = (string) ( $b['fulfilment_status'] ?? '' );
		if ( 'completed' === $f ) {
			$when = ! empty( $b['performed_on'] ) ? date_i18n( 'j M Y', strtotime( (string) $b['performed_on'] ) ) : '';
			return array( '<strong>' . esc_html__( 'Completed', 'hvacb' ) . '</strong>', '' !== $when ? esc_html( sprintf( /* translators: %s: date */ __( 'Done on %s', 'hvacb' ), $when ) ) : '' );
		}
		if ( 'in_progress' === $f ) {
			$at = ! empty( $b['started_at'] ) ? get_date_from_gmt( (string) $b['started_at'], 'j M, g:i a' ) : '';
			return array( '<strong>' . esc_html__( 'In progress', 'hvacb' ) . '</strong>', '' !== $at ? esc_html( sprintf( /* translators: %s: date and time */ __( 'Started %s', 'hvacb' ), $at ) ) : '' );
		}
		if ( 'no_show' === $f ) {
			return array( '<strong>' . esc_html__( 'No-show', 'hvacb' ) . '</strong>', '' );
		}
		return array( '<strong>' . esc_html__( 'Not started', 'hvacb' ) . '</strong>', esc_html__( 'The service date is set on completion', 'hvacb' ) );
	}
}
