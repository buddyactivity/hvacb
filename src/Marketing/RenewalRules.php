<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: is this customer at the moment when offering a new plan makes sense? A customer is "renewal due" when
 * their plan is about to end or run out, or has just ended or run out, and they hold no healthy plan.
 * It becomes a MailerPress tag; the owner's campaign or automation does the emailing, and MailerPress only
 * sends to contacts who agreed to offers.
 */
final class RenewalRules {
	const WINDOW_DAYS   = 30; // "ending soon"
	const LAPSED_DAYS   = 90; // how long after the end the offer still makes sense
	const LOW_UNITS     = 1;  // "last unit left", for plans of three or more

	/**
	 * @param array[] $views each: live (active|pending_start|expired|exhausted|cancelled), balance, granted_units, expires_on ('' for none)
	 */
	public static function due( array $views, string $today, int $window = self::WINDOW_DAYS ): bool {
		$soon  = gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) + $window * 86400 );
		$floor = gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) - self::LAPSED_DAYS * 86400 );
		$due   = false;
		foreach ( $views as $v ) {
			$live = (string) ( $v['live'] ?? '' );
			if ( 'cancelled' === $live || 'pending_start' === $live ) {
				if ( 'pending_start' === $live ) {
					return false; // a plan that has not started yet is a renewal already made
				}
				continue;
			}
			$ends = (string) ( $v['expires_on'] ?? '' );
			if ( 'active' === $live ) {
				$ending = ( '' !== $ends && $ends <= $soon )
					|| ( (int) ( $v['granted_units'] ?? 0 ) >= 3 && (int) $v['balance'] <= self::LOW_UNITS );
				if ( ! $ending ) {
					return false; // holds a healthy plan
				}
				$due = true;
			} elseif ( in_array( $live, array( 'expired', 'exhausted' ), true ) && ( '' === $ends || $ends >= $floor ) ) {
				$due = true;
			}
		}
		return $due;
	}
}
