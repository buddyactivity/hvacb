<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * F6: recipient-controlled *background interruption* preferences.
 * Private inbox, transactional email, and essential security/payment notices
 * remain accessible. Marketing consent is deliberately NOT managed here.
 */
final class RecipientPreferences {
	const VERSION = 1;
	const KEY_PREFIX = 'hvacb_notice_preferences_';

	public static function defaults(): array {
		return array(
			'routine_bookings' => 1,
			'routine_payments' => 1,
			'rewards' => 0,
			'plans' => 0,
			'team_summaries' => 0,
			'quiet_enabled' => 1,
			'quiet_start' => '22:00',
			'quiet_end' => '07:00',
		);
	}

	private static function meta_key( int $business_id ): string {
		return self::KEY_PREFIX . $business_id;
	}

	public static function normalize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$defaults = self::defaults();
		$out = array();
		foreach ( array( 'routine_bookings', 'routine_payments', 'rewards',
			'plans', 'team_summaries', 'quiet_enabled' ) as $key ) {
			$out[ $key ] = array_key_exists( $key, $raw ) ? ( empty( $raw[ $key ] ) ? 0 : 1 )
				: $defaults[ $key ];
		}
		foreach ( array( 'quiet_start', 'quiet_end' ) as $key ) {
			$value = (string) ( $raw[ $key ] ?? $defaults[ $key ] );
			$out[ $key ] = preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value )
				? $value : $defaults[ $key ];
		}
		return $out;
	}

	public static function for_user( int $uid ): ?array {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal ) { return null;
		}
		$stored = get_user_meta( $uid, self::meta_key( (int) $principal['business_id'] ), true );
		return self::normalize( $stored );
	}

	/** Only the currently authenticated recipient may save their own choices. */
	public static function save_current( array $posted ): ?array {
		$uid = get_current_user_id();
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal || $uid < 1 ) { return null;
		}
		$values = self::normalize( $posted );
		if ( ! update_user_meta( $uid, self::meta_key( (int) $principal['business_id'] ), $values ) ) {
			// WP returns false also when submitted preferences are unchanged.
			$saved = self::for_user( $uid );
			if ( $saved !== $values ) { return null;
			}
		}
		return $values;
	}

	/**
	 * One evaluation per recipient/batch before ANY browser delivery.
	 * No client flag can override server priority or current recipient access.
	 * @return array{action:string,reason:string,until:string}
	 */
	public static function evaluate( int $uid, array $batch, array $preview, int $now = 0 ): array {
		$blocked = static function ( string $why ) {
			return array( 'action' => 'mute', 'reason' => $why, 'until' => '' );
		};
		$p = self::for_user( $uid );
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $p || ! $principal ||
			(int) $principal['business_id'] !== (int) ( $batch['business_id'] ?? 0 ) ||
			(string) $principal['type'] !== (string) ( $batch['recipient_type'] ?? '' ) ) {
			return $blocked( 'recipient_no_longer_authorized' );
		}
		$category = (string) ( $preview['category'] ?? '' );
		$priority = (string) ( $batch['priority'] ?? 'routine' );
		// Truly urgent/actionable events bypass ROUTINE user mutes and
		// quiet hours, never browser permission or the business push gate.
		if ( ! in_array( $priority, array( 'urgent', 'action' ), true ) ) {
			$key = array(
				'booking' => 'routine_bookings',
				'payments' => 'routine_payments',
				'approval' => 'team_summaries',
				'approvals' => 'team_summaries',
				'digest' => 'team_summaries',
				'rewards' => 'rewards',
				'plan' => 'plans',
			)[ $category ] ?? '';
			if ( '' === $key ) { return $blocked( 'unrecognized_optional_category' );
			}
			if ( empty( $p[ $key ] ) ) { return $blocked( 'recipient_mutes_' . $key );
			}
			if ( ! empty( $p['quiet_enabled'] ) ) {
				$timestamp = $now > 0 ? $now : time();
				$timezone = wp_timezone_string();
				$quiet = NotificationPolicy::quiet_window(
					$timestamp, $timezone ?: 'UTC', $p
				);
				if ( ! empty( $quiet['quiet'] ) &&
					! empty( $quiet['quiet_until_utc'] ) ) {
					return array( 'action' => 'defer',
						'reason' => 'recipient_quiet_hours',
						'until' => (string) $quiet['quiet_until_utc'] );
				}
			}
		}
		return array( 'action' => 'allow', 'reason' => 'recipient_allowed', 'until' => '' );
	}
}
