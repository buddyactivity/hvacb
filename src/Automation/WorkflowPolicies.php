<?php
namespace HVACB\Automation;

defined( 'ABSPATH' ) || exit;

/**
 * One booking acceptance policy, stored alongside the other booking rules in
 * hvacb_booking. No parallel workflow option or legacy approval flag.
 *
 * Operational services consume this class; the Booking Rules screen is the
 * only place that writes these preferences. The minimum notice before an
 * appointment is NOT stored here: it is the single setting under Team, Booking
 * timing (hvacb_availability.min_notice).
 */
final class WorkflowPolicies {
	const OPTION = 'hvacb_booking';
	const MODES  = array( 'automatic', 'one_tap', 'timed', 'manual' );

	/** Defaults are deliberately safe for a fresh tenant, not copied from old settings. */
	public static function defaults(): array {
		return array(
			'booking_immediate'       => 'automatic',
			'booking_scheduled'       => 'manual',
			'booking_delay_hours'     => 2,
			'service_start'           => 'manual',
			'service_complete'        => 'manual',
			'service_start_delay_minutes' => 15,
			'service_complete_delay_minutes' => 60,
		);
	}

	public static function get(): array {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$defaults = self::defaults();
		$out = array_merge( $defaults, array_intersect_key( $raw, $defaults ) );
		foreach ( array( 'booking_immediate', 'booking_scheduled' ) as $key ) {
			if ( ! in_array( $out[ $key ], self::MODES, true ) ) { $out[ $key ] = $defaults[ $key ];
			}
		}
		foreach ( array( 'service_start', 'service_complete' ) as $key ) {
			if ( ! in_array( $out[ $key ], self::MODES, true ) ) { $out[ $key ] = $defaults[ $key ];
			}
		}
		$out['service_start_delay_minutes'] = max( 0, min( 1440, (int) $out['service_start_delay_minutes'] ) );
		$out['service_complete_delay_minutes'] = max( 0, min( 1440, (int) $out['service_complete_delay_minutes'] ) );
		$out['booking_delay_hours'] = max( 1, min( 168, (int) $out['booking_delay_hours'] ) );
		return $out;
	}

	/** Pure config merge; the screen makes ONE option update for all booking rules. */
	public static function merge_from_post( array $current, array $post ): array {
		foreach ( array( 'booking_immediate', 'booking_scheduled' ) as $key ) {
			$choice = sanitize_key( (string) ( $post[ $key ] ?? '' ) );
			$current[ $key ] = in_array( $choice, self::MODES, true ) ? $choice : self::defaults()[ $key ];
		}
		foreach ( array( 'service_start', 'service_complete' ) as $key ) {
			$choice = sanitize_key( (string) ( $post[ $key ] ?? '' ) );
			$current[ $key ] = in_array( $choice, self::MODES, true ) ? $choice : self::defaults()[ $key ];
		}
		$current['service_start_delay_minutes'] = min( 1440, absint( $post['service_start_delay_minutes'] ?? 15 ) );
		$current['service_complete_delay_minutes'] = min( 1440, absint( $post['service_complete_delay_minutes'] ?? 60 ) );
		$current['booking_delay_hours'] = max( 1, min( 168, absint( $post['booking_delay_hours'] ?? 2 ) ) );
		return $current;
	}

	public static function booking_mode( string $type, bool $staff_entry = false ): string {
		// A booking submitted by authorized team staff is already accepted.
		if ( $staff_entry ) { return 'automatic';
		}
		$key = 'scheduled' === $type ? 'booking_scheduled' : 'booking_immediate';
		return (string) self::get()[ $key ];
	}

	public static function needs_approval( string $type, bool $staff_entry = false ): bool {
		return 'automatic' !== self::booking_mode( $type, $staff_entry );
	}
}
