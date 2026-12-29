<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * F2.1 bounded external-interruption budget for the eventual sender.
 * An in-app thread update is NOT an interruption. Actual sends must check
 * this gate immediately before calling their transport.
 */
final class NotificationAttentionBudget {
	/** Per recipient/booking, rolling 24-hour soft target, excluding exceptions. */
	public static function allowance( string $mode ): int {
		if ( 'quiet' === $mode ) { return 1;
		}
		if ( 'detailed' === $mode ) { return 4;
		}
		return 3; // Smart/Balanced default.
	}

	/** Pure decision: count distinct logical external alerts, not device count. */
	public static function evaluate( string $priority, string $mode, int $already_sent, string $channel ): array {
		if ( 'in_app' === $channel ) { return array( 'allowed' => true, 'reason' => 'silent_inbox' );
		}
		if ( ! in_array( $channel, array( 'web_push', 'email' ), true ) ) {
			return array( 'allowed' => false, 'reason' => 'unsupported_channel' );
		}
		if ( in_array( $priority, array( 'urgent', 'action' ), true ) ) {
			return array( 'allowed' => true, 'reason' => 'action_or_urgent_exception' );
		}
		if ( 'important' === $priority ) {
			// A real booking change or verified financial receipt must not be
			// omitted just because routine notices used the budget.
			return array( 'allowed' => true, 'reason' => 'meaningful_transaction' );
		}
		if ( $already_sent >= self::allowance( $mode ) ) {
			return array( 'allowed' => false, 'reason' => 'routine_budget_exhausted' );
		}
		return array( 'allowed' => true, 'reason' => 'routine_budget_available' );
	}

	/**
	 * Count real channel handoffs for a single booking and recipient in 24h.
	 * Do not count plans, retries, previews or multiple devices twice.
	 */
	public static function handed_off_count( int $business_id, int $uid, int $booking_id, int $exclude_batch = 0, int $exclude_revision = 0 ): int {
		if ( ! $business_id || ! $uid || ! $booking_id ) { return 0;
		}
		global $wpdb;
		$attempts = $wpdb->prefix . 'hvacb_notification_dispatches';
		$batches = $wpdb->prefix . 'hvacb_notification_batches';
		$prefix = $wpdb->esc_like( 'booking:' . $booking_id . ':' ) . '%';
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT CONCAT(d.batch_id,':',d.revision)) FROM {$attempts} d
			INNER JOIN {$batches} b ON b.id=d.batch_id AND b.business_id=d.business_id
			WHERE d.business_id=%d AND b.recipient_user_id=%d
			AND b.batch_key LIKE %s AND d.status='handed_off'
			AND d.channel IN ('web_push','email') AND d.handed_off_at>=%s
			AND NOT (d.batch_id=%d AND d.revision=%d)",
			$business_id, $uid, $prefix, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			$exclude_batch, $exclude_revision
		) );
	}
}
