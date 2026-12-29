<?php
namespace HVACB\Growth;
defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class WinBackEligibility {
    public static function decide( array $facts, string $today, int $required_days = 90 ): array {
        foreach ( array(
            'verified' => 'unverified',
            'subscribed' => 'marketing_consent_required',
        ) as $field => $reason ) {
            if ( empty( $facts[$field] ) ) { return array( 'eligible' => false, 'reason' => $reason );
            }
        }
        foreach ( array(
            'future_booking' => 'upcoming_booking',
            'open_case' => 'unresolved_case',
            'plan_active' => 'active_service_plan',
            'already_rewarded' => 'already_rewarded',
        ) as $field => $reason ) {
            if ( ! empty( $facts[$field] ) ) { return array( 'eligible' => false, 'reason' => $reason );
            }
        }
        $last = (string) ( $facts['last_completed_paid_date'] ?? '' );
        if ( ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $last ) ) {
            return array( 'eligible' => false, 'reason' => 'no_completed_paid_service' );
        }
        $start = strtotime( $last . ' 12:00:00 UTC' );
        $end = strtotime( $today . ' 12:00:00 UTC' );
        if ( false === $start || false === $end || $start > $end ) {
            return array( 'eligible' => false, 'reason' => 'invalid_date' );
        }
        $days = (int) floor( ( $end - $start ) / 86400 );
        return array( 'eligible' => $days >= max( 30, $required_days ),
            'reason' => $days >= max( 30, $required_days ) ? 'eligible' : 'not_yet_inactive',
            'days_inactive' => $days );
    }
}
