<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Plain-language health of the email set-up. Pure: facts in, a list of checks out. */
final class EmailStatusRules {

	/** "never", "just now", "5 minutes ago", "3 hours ago", "2 days ago". */
	public static function ago( int $ts, int $now ): string {
		if ( $ts < 1 ) {
			return __( 'Never', 'hvacb' );
		}
		$d = max( 0, $now - $ts );
		if ( $d < 90 ) {
			return __( 'Just now', 'hvacb' );
		}
		if ( $d < 5400 ) {
			return sprintf( __( '%d minutes ago', 'hvacb' ), (int) round( $d / 60 ) );
		}
		if ( $d < 129600 ) {
			return sprintf( __( '%d hours ago', 'hvacb' ), (int) round( $d / 3600 ) );
		}
		return sprintf( __( '%d days ago', 'hvacb' ), (int) round( $d / 86400 ) );
	}

	/**
	 * @param array $f mailerpress_on, mailerpress_present, crm_present, sweep_scheduled, plans_on, plans_scheduled, marketing_scheduled,
	 *                 marketing_error (string), customers, verified, opted_in
	 * @return array[] each: label, state (ok|warn|off), note
	 */
	public static function checks( array $f ): array {
		$out = array();
		$out[] = ! empty( $f['sweep_scheduled'] )
			? array( 'label' => __( 'Reminders', 'hvacb' ), 'state' => 'ok', 'note' => __( 'The hourly check that sends reminders is scheduled.', 'hvacb' ) )
			: array( 'label' => __( 'Reminders', 'hvacb' ), 'state' => 'warn', 'note' => __( 'The hourly reminder check is not scheduled. Visit any page of the site to start it; if it stays missing, ask your host to check WordPress scheduled tasks.', 'hvacb' ) );
		if ( ! empty( $f['plans_on'] ) ) {
			$out[] = ! empty( $f['plans_scheduled'] )
				? array( 'label' => __( 'Plans, daily job', 'hvacb' ), 'state' => 'ok', 'note' => __( 'Expiry, "ends soon" notices and visit reminders run every night.', 'hvacb' ) )
				: array( 'label' => __( 'Plans, daily job', 'hvacb' ), 'state' => 'warn', 'note' => __( 'The nightly plan job is not scheduled.', 'hvacb' ) );
		}
		$out[] = ! empty( $f['crm_present'] )
			? array( 'label' => __( 'Customers', 'hvacb' ), 'state' => 'ok', 'note' => __( 'Connected.', 'hvacb' ) )
			: array( 'label' => __( 'Customers', 'hvacb' ), 'state' => 'off', 'note' => __( 'Not active. Customers are not copied to the CRM.', 'hvacb' ) );
		if ( empty( $f['mailerpress_on'] ) ) {
			$out[] = array( 'label' => __( 'MailerPress', 'hvacb' ), 'state' => 'off', 'note' => __( 'Switched off for this business. Customer emails still go out by the website\'s own email.', 'hvacb' ) );
		} elseif ( empty( $f['mailerpress_present'] ) ) {
			$out[] = array( 'label' => __( 'MailerPress', 'hvacb' ), 'state' => 'warn', 'note' => __( 'Switched on here, but the email marketing tool is not active. Customers are not added to it.', 'hvacb' ) );
		} else {
			$err   = trim( (string) ( $f['marketing_error'] ?? '' ) );
			$out[] = '' === $err
				? array( 'label' => __( 'MailerPress', 'hvacb' ), 'state' => 'ok', 'note' => ! empty( $f['marketing_scheduled'] ) ? __( 'Connected. Customer details are refreshed every night.', 'hvacb' ) : __( 'Connected. The nightly refresh is not scheduled yet.', 'hvacb' ) )
				: array( 'label' => __( 'MailerPress', 'hvacb' ), 'state' => 'warn', 'note' => sprintf( __( 'The last update failed: %s', 'hvacb' ), $err ) );
		}
		$c = (int) ( $f['customers'] ?? 0 );
		$out[] = $c < 1
			? array( 'label' => __( 'Customers you can email', 'hvacb' ), 'state' => 'off', 'note' => __( 'No customer with a real email address in the last 90 days.', 'hvacb' ) )
			: array( 'label' => __( 'Customers you can email', 'hvacb' ), 'state' => 'ok', 'note' => sprintf( __( '%1$d customers in the last 90 days: %2$d confirmed their email, %3$d agreed to offers.', 'hvacb' ), $c, (int) $f['verified'], (int) $f['opted_in'] ) );
		return $out;
	}
}
