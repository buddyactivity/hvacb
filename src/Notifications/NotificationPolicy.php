<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/** F2 deterministic attention decisions; NEVER sends push or email. */
final class NotificationPolicy {
	const VERSION = 'smart-v1';

	/** Local quiet-hours window in a validated business timezone. */
	public static function quiet_window( int $timestamp, string $timezone, array $settings ): array {
		$empty = array( 'quiet' => false, 'quiet_until_utc' => '' );
		$start = (string) ( $settings['quiet_start'] ?? '22:00' );
		$end = (string) ( $settings['quiet_end'] ?? '07:00' );
		if ( $start === $end ) { return $empty;
		}
		try {
			$local = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new \DateTimeZone( $timezone ?: 'UTC' ) );
			$clock = $local->format( 'H:i' );
			$overnight = $start > $end;
			$quiet = $overnight ? ( $clock >= $start || $clock < $end ) : ( $clock >= $start && $clock < $end );
			if ( ! $quiet ) { return $empty;
			}
			$parts = explode( ':', $end );
			$until = $local->setTime( (int) $parts[0], (int) $parts[1], 0 );
			if ( $overnight && $clock >= $start ) { $until = $until->modify( '+1 day' );
			}
			return array( 'quiet' => true, 'quiet_until_utc' => gmdate( 'Y-m-d H:i:s', $until->getTimestamp() ) );
		} catch ( \Exception $e ) {
			return $empty;
		}
	}

	/** Pure plan; caller supplies trusted context, not public request flags. */
	public static function decide( string $type, string $recipient, array $settings, array $context = array() ): array {
		$contract = EventRegistry::contract( $type );
		$mode = (string) ( $settings['mode'] ?? 'balanced' );
		if ( ! in_array( $mode, NotificationSettings::MODES, true ) ) { $mode = 'balanced';
		}
		$priority = (string) ( $contract['priority'] ?? 'optional' );
		$topic = (string) ( $contract['topic'] ?? 'unknown' );
		$now = (int) ( $context['timestamp'] ?? time() );
		$plan = static function ( string $action, string $reason, string $when = '' ) use ( $mode, $priority, $topic ) {
			return array( 'action' => $action, 'reason_code' => $reason, 'available_at' => $when,
				'priority' => $priority, 'topic' => $topic, 'mode' => $mode, 'delivery_enabled' => false );
		};
		if ( ! $contract || ! in_array( $recipient, array( 'team', 'customer' ), true ) ) { return $plan( 'inbox_only', 'invalid_contract' );
		}
		$aud = (array) $contract['audience'];
		if ( ( 'customer' === $recipient && ! in_array( 'customer', $aud, true ) ) ||
			( 'team' === $recipient && ! array_intersect( $aud, array( 'team', 'staff' ) ) ) ) {
			return $plan( 'inbox_only', 'recipient_not_targeted' );
		}
		if ( ! empty( $context['superseded'] ) ) { return $plan( 'inbox_only', 'source_state_superseded' );
		}
		if ( 'marketing.offer' === $type && empty( $context['marketing_consented'] ) ) { return $plan( 'suppress_external', 'marketing_consent_missing' );
		}
		if ( 'marketing.offer' === $type && ! empty( $settings['pause_engagement_for_open_cases'] ) && ! empty( $context['complaint_open'] ) ) {
			return $plan( 'suppress_external', 'service_recovery_active' );
		}
		if ( 'loyalty.points_posted' === $type && empty( $settings['customer_rewards'] ) ) { return $plan( 'inbox_only', 'reward_alerts_disabled' );
		}
		if ( ! empty( $context['repeated_recent'] ) && ! in_array( $priority, array( 'urgent', 'action' ), true ) ) {
			return $plan( 'inbox_only', 'repeat_no_new_attention' );
		}
		if ( 'optional' === $priority ) { return $plan( 'digest', 'marketing_digest_opt_in' );
		}
		// Three separate booking approvals within one minute should produce
		// one manager work-queue prompt, not three device interruptions.
		if ( 'team' === $recipient && 'booking.requested' === $type &&
			! empty( $settings['team_digest'] ) && empty( $context['time_sensitive'] ) ) {
			if ( ! empty( $context['quiet'] ) ) {
				return $plan( 'defer', 'recipient_quiet_hours', (string) ( $context['quiet_until_utc'] ?? '' ) );
			}
			return $plan( 'digest_pending', 'batch_new_booking_approvals', gmdate( 'Y-m-d H:i:s', $now + 60 ) );
		}
		if ( in_array( $priority, array( 'urgent', 'action' ), true ) || ! empty( $context['time_sensitive'] ) ) {
			return $plan( 'immediate', 'time_sensitive_or_action_required' );
		}
		// Never wake a recipient for a routine merge during their quiet hours.
		if ( ! empty( $context['quiet'] ) ) { return $plan( 'defer', 'recipient_quiet_hours', (string) ( $context['quiet_until_utc'] ?? '' ) );
		}
		// Replace a closely repeated schedule notice with the latest details.
		if ( 'booking.rescheduled' === $type && ! empty( $context['recent_schedule_update'] ) ) {
			return $plan( 'replace_pending', 'latest_schedule_wins', gmdate( 'Y-m-d H:i:s', $now + 60 ) );
		}
		$window = 'detailed' === $mode ? 60 : ( 'quiet' === $mode ? 300 : 120 );
		if ( 'customer' === $recipient && 'service.completed' === $type ) {
			return $plan( 'merge_pending', 'wait_for_verified_payment_and_points', gmdate( 'Y-m-d H:i:s', $now + $window ) );
		}
		if ( 'customer' === $recipient && 'payment.settled' === $type && ! empty( $context['recent_completion'] ) ) {
			return $plan( 'merge_pending', 'combine_with_service_completion', gmdate( 'Y-m-d H:i:s', $now + min( 60, $window ) ) );
		}

		if ( 'team' === $recipient && ! empty( $settings['team_digest'] ) &&
			( 'routine' === $priority || ( 'quiet' === $mode && 'important' === $priority ) ) ) {
			return $plan( 'digest', 'team_summary_preferred' );
		}
		if ( 'routine' === $priority ) { return $plan( 'inbox_only', 'routine_progress_thread_only' );
		}
		return $plan( 'immediate', 'meaningful_booking_or_money_update' );
	}
}
