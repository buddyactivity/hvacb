<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * One sane SaaS default per new business. Notification modes are a *decision
 * policy*, never permission to send promotional content or bypass auth.
 */
final class NotificationSettings {
	const OPTION = 'hvacb_notification_settings';
	const VERSION = 'smart-v1';
	const MODES = array( 'balanced', 'quiet', 'detailed' );

	public static function defaults(): array {
		return array(
			'mode' => 'balanced',
			'quiet_start' => '22:00',
			'quiet_end' => '07:00',
			'digest_hour' => 8,
			'customer_rewards' => 1,
			'team_digest' => 1,
			'push_enabled' => 1,
			'subscription_renewal_email' => 0,
			'subscription_reminder_days' => 3,
			'pause_engagement_for_open_cases' => 1,
		);
	}

	/** Sanitize only approved keys. Excludes an owner-granted marketing consent. */
	public static function normalize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$default = self::defaults();
		$mode = sanitize_key( (string) ( $raw['mode'] ?? $default['mode'] ) );
		if ( ! in_array( $mode, self::MODES, true ) ) { $mode = 'balanced';
		}
		$time = static function ( $v, $fallback ) {
			$v = (string) $v;
			return preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $v ) ? $v : $fallback;
		};
		return array(
			'mode' => $mode,
			'quiet_start' => $time( $raw['quiet_start'] ?? $default['quiet_start'], $default['quiet_start'] ),
			'quiet_end' => $time( $raw['quiet_end'] ?? $default['quiet_end'], $default['quiet_end'] ),
			'digest_hour' => max( 0, min( 23, (int) ( $raw['digest_hour'] ?? $default['digest_hour'] ) ) ),
			'customer_rewards' => empty( $raw['customer_rewards'] ) ? 0 : 1,
			'team_digest' => empty( $raw['team_digest'] ) ? 0 : 1,
			'push_enabled' => empty( $raw['push_enabled'] ) ? 0 : 1,
			'subscription_renewal_email' => empty( $raw['subscription_renewal_email'] ) ? 0 : 1,
			'subscription_reminder_days' => max( 1, min( 14, (int) ( $raw['subscription_reminder_days'] ?? 3 ) ) ),
			'pause_engagement_for_open_cases' => empty( $raw['pause_engagement_for_open_cases'] ) ? 0 : 1,
		);
	}

	public static function get(): array {
		$stored = get_option( self::OPTION, null );
		return self::normalize( is_array( $stored ) ? $stored + self::defaults() : self::defaults() );
	}

	/** Called solely by the verified owner/manager settings form. */
	public static function save( array $posted ): array {
		$values = self::normalize( $posted );
		update_option( self::OPTION, $values, false );
		return $values;
	}
}
