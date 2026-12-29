<?php
/** Pure planner for one combined booking points notification; zero side effects.
 * Installed but not active until PointsDigestBridge is explicitly enabled.
 */
namespace HVACB\Notifications;

final class PointsDigestPlanner {
    public const SUMMARY_KEY = 'points_earned:booking_summary_v1';
    private const TYPES = array( 'booking_completed' => true, 'booking_milestone' => true );
    private const PENDING = array( 'pending_user' => true, 'credit_verify' => true, 'ready' => true );
    private const REFUND = array( 'refunded' => true, 'part_refunded' => true, 'partially_refunded' => true );

    public static function decide( array $booking, array $events, array $existingNoticeKinds,
        int $businessId, string $activationUtc, string $nowUtc, array $ruleLabels = array(),
        int $quietSeconds = 180 ): array {
        $bookingId = (int) ( $booking['id'] ?? 0 );
        if ( $bookingId < 1 || $businessId < 1 ) { return self::stop( 'invalid_booking' );
        }
        if ( (string) ( $booking['status'] ?? '' ) !== 'success'
            || (string) ( $booking['confirmation_status'] ?? '' ) !== 'confirmed'
            || (string) ( $booking['fulfilment_status'] ?? '' ) !== 'completed'
            || ! empty( $booking['is_test'] ) || ! empty( $booking['is_enquiry'] )
            || (int) ( $booking['total_minor'] ?? 0 ) <= 0
            || (int) ( $booking['paid_minor'] ?? 0 ) < (int) ( $booking['total_minor'] ?? 0 )
            || (string) ( $booking['payment_state'] ?? '' ) !== 'paid'
            || ! empty( self::REFUND[ (string) ( $booking['payment_state'] ?? '' ) ] ) ) {
            return self::stop( 'not_eligible' );
        }
        if ( (string) ( $booking['crm_sync_status'] ?? '' ) !== 'success' ) { return self::stop( 'crm_not_ready' );
        }
        if ( (int) ( $booking['paid_event_fired'] ?? 0 ) !== 1 ) { return self::stop( 'order_settlement_not_committed' );
        }
        $completedAt = self::utc( (string) ( $booking['completed_at'] ?? '' ) );
        $activatedAt = self::utc( $activationUtc );
        $now = self::utc( $nowUtc );
        if ( $completedAt === null || $activatedAt === null || $now === null ) { return self::stop( 'invalid_time' );
        }
        if ( $completedAt < $activatedAt ) { return self::stop( 'historical_booking' );
        }
        if ( $now < $completedAt ) { return self::stop( 'in_future' );
        }
        foreach ( $existingNoticeKinds as $kind ) {
            if ( str_starts_with( (string) $kind, 'points_earned:' ) || $kind === 'points_earned' ) { return self::stop( 'already_notified' );
            }
        }
        if ( count( $events ) > 200 ) { return self::stop( 'too_many_events' );
        }
        $seen = array();
        $entries = array();
        $userId = 0;
        $pending = false;
        $maxProcessed = $completedAt;
        $expectedOrder = (int) ( $booking['order_id'] ?? 0 );

        foreach ( $events as $event ) {
            if ( ! is_array( $event ) ) { return self::stop( 'invalid_event' );
            }
            if ( (int) ( $event['source_id'] ?? 0 ) !== $bookingId
                || (int) ( $event['business_id'] ?? 0 ) !== $businessId ) { return self::stop( 'source_mismatch' );
            }
            $type = (string) ( $event['event_type'] ?? '' );
            if ( ! isset( self::TYPES[ $type ] ) ) { continue;
            }
            $eventId = (int) ( $event['id'] ?? 0 );
            if ( $eventId < 1 || isset( $seen[ $eventId ] ) ) { return self::stop( 'duplicate_or_missing_event_id' );
            }
            $seen[ $eventId ] = true;
            $points = (int) ( $event['points'] ?? 0 );
            if ( $points <= 0 ) { continue;
            }
            $status = (string) ( $event['status'] ?? '' );
            if ( isset( self::PENDING[ $status ] ) ) { $pending = true; continue; }
            if ( $status === 'held_refund_review' ) { return self::stop( 'refund_review' );
            }
            if ( $status !== 'processed' ) { continue;
            }
            $eventUser = (int) ( $event['wp_user_id'] ?? 0 );
            if ( $eventUser < 1 ) { return self::stop( 'processed_without_account' );
            }
            if ( $userId > 0 && $userId !== $eventUser ) { return self::stop( 'multiple_user_accounts' );
            }
            $userId = $eventUser;
            $processedAt = self::utc( (string) ( $event['processed_at'] ?? '' ) );
            if ( $processedAt === null ) { return self::stop( 'missing_processed_time' );
            }
            $maxProcessed = max( $maxProcessed, $processedAt );
            $data = json_decode( (string) ( $event['data'] ?? '' ), true );
            $data = is_array( $data ) ? $data : array();
            if ( $expectedOrder > 0 && isset( $data['order_id'] )
                && (int) $data['order_id'] !== $expectedOrder ) { return self::stop( 'order_mismatch' );
            }
            $ruleId = (string) ( $event['rule_id'] ?? '' );
            $label = $type === 'booking_completed' ? 'Booking completion points' : 'Milestone bonus';
            if ( $type === 'booking_milestone' ) {
                $savedLabel = trim( (string) ( $data['label'] ?? '' ) );
                $ruleLabel = trim( (string) ( $ruleLabels[ $ruleId ] ?? '' ) );
                if ( $savedLabel !== '' ) { $label = $savedLabel;
                } elseif ( $ruleLabel !== '' ) { $label = $ruleLabel;
                }
            }
            $entries[] = array( 'event_id' => $eventId, 'label' => $label, 'points' => $points );
        }
        if ( $pending ) { return self::stop( 'awaiting_delayed_awards' );
        }
        if ( ! $entries ) { return self::stop( 'no_processed_points' );
        }
        if ( $now < $maxProcessed + max( 0, $quietSeconds ) ) {
            return array( 'state' => 'defer', 'reason' => 'settling_window',
                'retry_after_seconds' => $maxProcessed + max( 0, $quietSeconds ) - $now );
        }
        usort( $entries, static fn( array $a, array $b ): int => $a['event_id'] <=> $b['event_id'] );
        $sum = 0;
        foreach ( $entries as $entry ) {
            if ( $entry['points'] > PHP_INT_MAX - $sum ) { return self::stop( 'points_overflow' );
            }
            $sum += $entry['points'];
        }
        return array( 'state' => 'ready', 'reason' => 'all_posted', 'booking_id' => $bookingId,
            'user_id' => $userId, 'notice_key' => self::SUMMARY_KEY,
            'total_points' => $sum, 'breakdown' => $entries );
    }
    private static function stop( string $reason ): array {
        return array( 'state' => 'skip', 'reason' => $reason );
    }
    private static function utc( string $value ): ?int {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value ) ) { return null;
        }
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
        return $date && $date->format( 'Y-m-d H:i:s' ) === $value ? $date->getTimestamp() : null;
    }
}
