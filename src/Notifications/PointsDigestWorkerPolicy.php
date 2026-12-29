<?php
/** Pure retry and scheduling decision table. No WordPress side effects. */
namespace HVACB\Notifications;

final class PointsDigestWorkerPolicy {
    public static function next( array $decision ): array {
        $state = (string) ( $decision['state'] ?? '' );
        if ( $state === 'ready' ) { return array( 'action' => 'attempt_one_send' );
        }
        if ( $state === 'defer' && (string) ( $decision['reason'] ?? '' ) === 'settling_window' ) {
            return array( 'action' => 'schedule_once', 'after_seconds' => max( 1, (int) ( $decision['retry_after_seconds'] ?? 1 ) ) );
        }
        if ( $state === 'skip' && in_array( (string) ( $decision['reason'] ?? '' ), array(
            'awaiting_delayed_awards', 'no_processed_points', 'crm_not_ready', 'order_settlement_not_committed'
        ), true ) ) { return array( 'action' => 'wait_for_new_award_or_sync' );
        }
        return array( 'action' => 'stop' );
    }
    public static function onMailFailure( int $numberOfConsecutiveFailures ): array {
        if ( $numberOfConsecutiveFailures < 1 ) { throw new \InvalidArgumentException( 'invalid_attempt_count' );
        }
        if ( $numberOfConsecutiveFailures > 5 ) { return array( 'action' => 'flag_for_admin_review' );
        }
        return array( 'action' => 'schedule_once',
            'after_seconds' => 120 * ( 2 ** ( $numberOfConsecutiveFailures - 1 ) ) );
    }
}
