<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

/**
 * "Remind again after" for each service: how many days after a completed visit that service is due again.
 *
 * The owner sets it once per service on HVACB > Booking catalogue. It is stored where the repeat-service
 * audience and the booking page's Next service card already read it (AudienceEngine config, `cycles`,
 * product id => days), so there is one setting and nothing to keep in step. A booking can still move or
 * switch off its own reminder (ServiceReturn); this is only the default every booking starts from.
 *
 * No value is ever set for the owner: a service with no value has no reminder.
 */
final class ServiceCycles {
	/** Days offered in the catalogue. A value saved earlier that is not in this list is still shown as its own choice. */
	const PRESETS = array( 30, 90, 180, 270, 365, 730 );

	/** Days for one service, 0 when it has no reminder. */
	public static function days( int $product ): int {
		return ServiceReturn::cycle_days( $product );
	}

	/** Number of services that have a reminder. */
	public static function count(): int {
		$c = AudienceEngine::config();
		return count( array_filter( (array) $c['cycles'] ) );
	}

	public static function label( int $days ): string {
		switch ( $days ) {
			case 30:
				return __( '1 month', 'hvacb' );
			case 90:
				return __( '3 months', 'hvacb' );
			case 180:
				return __( '6 months', 'hvacb' );
			case 270:
				return __( '9 months', 'hvacb' );
			case 365:
				return __( '12 months', 'hvacb' );
			case 730:
				return __( '2 years', 'hvacb' );
		}
		/* translators: %d: number of days */
		return sprintf( _n( '%d day', '%d days', $days, 'hvacb' ), $days );
	}

	/** @return array<int,string> days => label, with 0 meaning no reminder, in ascending order */
	public static function choices( int $current ): array {
		$out = array( 0 => __( 'No reminder', 'hvacb' ) );
		foreach ( self::PRESETS as $d ) {
			$out[ $d ] = self::label( $d );
		}
		if ( $current > 0 && ! isset( $out[ $current ] ) ) {
			$out[ $current ] = self::label( $current );
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Save the choices for the services that were on the submitted form. Services not in the list keep what they had.
	 *
	 * @param array<int,int> $by_product product id => days (0 removes the reminder)
	 * @return bool whether anything changed
	 */
	public static function save( array $by_product ): bool {
		$cfg    = AudienceEngine::config();
		$before = is_array( $cfg['cycles'] ) ? $cfg['cycles'] : array();
		$cycles = $before;
		foreach ( $by_product as $pid => $days ) {
			$pid = (int) $pid;
			if ( $pid < 1 || 'fluent-products' !== get_post_type( $pid ) ) {
				continue;
			}
			$days = (int) $days;
			if ( $days < 1 ) {
				unset( $cycles[ $pid ] );
			} else {
				$cycles[ $pid ] = max( 1, min( 3650, $days ) );
			}
		}
		if ( $cycles == $before ) { // phpcs:ignore Universal.Operators.StrictComparisons -- order of keys does not matter
			return false;
		}
		$cfg['cycles'] = $cycles;
		update_option( AudienceEngine::OPTION, $cfg, false );
		return true;
	}
}
