<?php
/**
 * Activation and deactivation.
 *
 * @package HVACB
 */

namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {

	public static function activate(): void {
		\HVACB\Database\Installer::install();
		AccessControl::install();
		update_option( 'hvacb_installed_version', HVACB_VERSION, false );
		// Product default: one combined points email per booking. add_option never overwrites an
		// existing choice, so a site that already set (or switched off) the digest keeps its setting.
		add_option(
			\HVACB\Notifications\PointsDigestBridge::OPTION,
			array( 'enabled' => true, 'activated_at' => gmdate( 'Y-m-d H:i:s' ) ),
			'',
			false
		);
	}

	/**
	 * Deactivation keeps all data. Recurring jobs are removed (they register themselves again whenever the
	 * plugin loads), but one-time jobs stay: a plugin update deactivates and reactivates within seconds, and
	 * the reminders, payment follow-ups, email retries and CRM syncs queued for customers must survive it.
	 * Uninstall removes everything.
	 */
	public static function deactivate(): void {
		self::clear_scheduled( false );
	}

	/**
	 * Removes the scheduled events HVACB owns. All HVACB cron hooks share the hvacb_ prefix, so new jobs
	 * need no entry here.
	 *
	 * @param bool $include_one_time Also remove one-time jobs (customer work already queued).
	 * @return int Number of events cleared.
	 */
	public static function clear_scheduled( bool $include_one_time = true ): int {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$count = 0;
		foreach ( is_array( $crons ) ? $crons : array() as $events ) {
			foreach ( (array) $events as $hook => $by_key ) {
				if ( 0 !== strpos( (string) $hook, 'hvacb_' ) ) {
					continue;
				}
				foreach ( (array) $by_key as $key => $event ) {
					$recurring = ! empty( $event['schedule'] );
					if ( ! $recurring && ! $include_one_time ) {
						continue;
					}
					$args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
					wp_clear_scheduled_hook( (string) $hook, $args );
					++$count;
				}
			}
		}
		return $count;
	}
}
