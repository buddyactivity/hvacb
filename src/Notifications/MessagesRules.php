<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure rules for the Messages & alerts screen: which tabs exist, which settings
 * each tab owns, how a partial form merges into the stored settings, and how the
 * overview summarises health. No database, no WordPress.
 */
final class MessagesRules {

	const TAB_OVERVIEW = 'overview';
	const TAB_CUSTOMER = 'customer';
	const TAB_STUDIO   = 'studio';
	const TAB_QUIET    = 'quiet';
	const TAB_CHANNELS = 'channels';

	/** Tab key => label, in display order. */
	public static function tabs(): array {
		return array(
			self::TAB_OVERVIEW => 'Overview',
			self::TAB_QUIET    => 'Quiet hours',
			self::TAB_CHANNELS => 'Channels',
		);
	}

	public static function tab( string $tab ): string {
		// Customer email settings remain a valid POST section, but no longer an operations-area tab.
		if ( self::TAB_CUSTOMER === $tab ) { return self::TAB_CUSTOMER;
		}
		return isset( self::tabs()[ $tab ] ) ? $tab : self::TAB_OVERVIEW;
	}

	/**
	 * The stored notification settings each saveable tab owns. 'values' are
	 * typed fields (kept when absent from the post), 'flags' are checkboxes
	 * (absent means off). A tab saves only its own keys, so saving one tab can
	 * never switch off another tab's checkboxes.
	 */
	public static function sections(): array {
		return array(
			self::TAB_CUSTOMER => array(
				'values' => array( 'subscription_reminder_days' ),
				'flags'  => array( 'subscription_renewal_email' ),
			),
			self::TAB_QUIET    => array(
				'values' => array( 'mode', 'quiet_start', 'quiet_end', 'digest_hour' ),
				'flags'  => array( 'team_digest' ),
			),
			self::TAB_CHANNELS => array(
				'values' => array(),
				'flags'  => array( 'push_enabled', 'customer_rewards', 'pause_engagement_for_open_cases' ),
			),
		);
	}

	/** Stored settings with only this tab's posted keys applied. Unknown tab: unchanged. */
	public static function merge( array $current, array $posted, string $section ): array {
		$map = self::sections();
		if ( ! isset( $map[ $section ] ) ) {
			return $current;
		}
		$out = $current;
		foreach ( $map[ $section ]['values'] as $key ) {
			if ( array_key_exists( $key, $posted ) ) {
				$out[ $key ] = $posted[ $key ];
			}
		}
		foreach ( $map[ $section ]['flags'] as $key ) {
			$out[ $key ] = empty( $posted[ $key ] ) ? 0 : 1;
		}
		return $out;
	}

	/** @param array[] $checks each with a 'state' of ok|warn|off */
	public static function summary( array $checks ): array {
		$warnings = 0;
		foreach ( $checks as $check ) {
			if ( 'warn' === ( $check['state'] ?? '' ) ) {
				$warnings++;
			}
		}
		return array( 'state' => $warnings > 0 ? 'warn' : 'ok', 'warnings' => $warnings );
	}

	/**
	 * The most recently sent emails first; never-sent rows are left out.
	 *
	 * @param array[] $rows each with 'ts' (unix seconds, 0 = never)
	 */
	public static function recent( array $rows, int $limit ): array {
		$sent = array_values( array_filter( $rows, static function ( $row ) {
			return (int) ( $row['ts'] ?? 0 ) > 0;
		} ) );
		usort( $sent, static function ( $a, $b ) {
			return (int) $b['ts'] <=> (int) $a['ts'];
		} );
		return array_slice( $sent, 0, max( 0, $limit ) );
	}

	/** How many of these emails are switched off. */
	public static function off_count( array $rows ): int {
		$off = 0;
		foreach ( $rows as $row ) {
			if ( empty( $row['on'] ) ) {
				$off++;
			}
		}
		return $off;
	}
}
