<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * F8 shared fail-closed channel boundary.
 * Booking batches have completed source-checked composition. Domain events
 * remain private until explicit consent/complaint and delivery QA ships.
 */
final class ExternalAttentionGate {
	public static function evaluate( array $batch, string $channel ): array {
		if ( ! in_array( $channel, array( 'web_push', 'email' ), true ) ) {
			return array( 'allowed' => false, 'reason' => 'unsupported_channel' );
		}
		$key = (string) ( $batch['batch_key'] ?? '' );
		$audience = (string) ( $batch['recipient_type'] ?? '' );
		if ( ! in_array( $audience, array( 'customer', 'team' ), true ) ) {
			return array( 'allowed' => false, 'reason' => 'invalid_recipient' );
		}
		// Existing transactional BookingMail/PlanMail remain their own
		// approved senders; no F8 shared-email channel exists.
		if ( 'email' === $channel ) {
			return array( 'allowed' => false, 'reason' => 'no_shared_email_sender' );
		}
		if ( preg_match( '/^booking:[1-9][0-9]*:/D', $key ) ||
			0 === strpos( $key, 'approval:window:' ) ||
			0 === strpos( $key, 'daily:digest:' ) ) {
			// Actual consent, owner enablement, permissions, batch revision,
			// native booking source and attention limits are checked downstream.
			return array( 'allowed' => true, 'reason' => 'booking_verified_path' );
		}
		return array( 'allowed' => false,
			'reason' => 'domain_external_delivery_not_enabled' );
	}
}
