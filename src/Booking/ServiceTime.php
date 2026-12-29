<?php
namespace HVACB\Booking;

use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/**
 * Whether customers see "N min" next to a service.
 *
 * Only what customers SEE changes. The minutes still decide how long a team member is blocked on the
 * calendar, so every service keeps its time either way. The owner's choice (Booking rules) wins;
 * until they choose, the industry decides.
 */
final class ServiceTime {

	/** Industries where the length of the session is part of what the customer buys. */
	const SHOWN_BY_DEFAULT = array( 'salon', 'pet-services', 'pet-clinic', 'driving-school', 'lawyer', 'automotive', 'hvac' );

	public static function default_for( string $industry ): bool {
		return in_array( sanitize_key( $industry ), self::SHOWN_BY_DEFAULT, true );
	}

	/** The owner's saved choice if there is one, else the industry's default. */
	public static function shown( ?array $saved = null, ?string $industry = null ): bool {
		if ( null === $saved ) {
			$saved = get_option( 'hvacb_booking', array() );
		}
		$saved = is_array( $saved ) ? $saved : array();
		if ( array_key_exists( 'show_duration', $saved ) ) {
			return ! empty( $saved['show_duration'] );
		}
		return self::default_for( null === $industry ? BusinessContext::type() : $industry );
	}
}
