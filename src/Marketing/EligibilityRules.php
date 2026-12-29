<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: would this customer receive a marketing campaign, and if not, why? Answers in plain words so the owner
 * can tell a customer what to do. HVACB never marks anyone subscribed: only MailerPress's confirmation link does.
 */
final class EligibilityRules {
	const YES     = 'yes';
	const WAITING = 'waiting';
	const NO      = 'no';

	/**
	 * @param array $f real_booking, sync_on, ticked (offers box ticked on a booking), in_mailerpress, status (subscribed|pending|unsubscribed|other), verified
	 * @return array{state:string,summary:string,lines:array[]} lines: [tone ok|warn|no|info, text]
	 */
	public static function explain( array $f ): array {
		$lines = array();
		$lines[] = array( ! empty( $f['real_booking'] ) ? 'ok' : 'no', ! empty( $f['real_booking'] ) ? 'Has a real booking with this email.' : 'No real booking uses this email. Test bookings and walk-ins without an email never reach your marketing list.' );
		$lines[] = array( ! empty( $f['verified'] ) ? 'ok' : 'info', ! empty( $f['verified'] ) ? 'Email confirmed. (This is not consent to marketing.)' : 'Email not confirmed yet. (Does not affect campaigns.)' );
		$lines[] = array( ! empty( $f['ticked'] ) ? 'ok' : 'info', ! empty( $f['ticked'] ) ? 'Ticked "Send me offers" when booking.' : 'Has not ticked "Send me offers".' );

		if ( empty( $f['real_booking'] ) ) {
			return self::out( self::NO, 'No. There is no real booking with this email.', $lines );
		}
		if ( empty( $f['sync_on'] ) ) {
			$lines[] = array( 'no', 'Sending customers to your marketing list is switched off.' );
			return self::out( self::NO, 'No. Sending customers to your marketing list is switched off.', $lines );
		}
		if ( empty( $f['in_mailerpress'] ) ) {
			$lines[] = array( 'warn', 'Not on your marketing list yet. It is added a minute after a booking or change, or press Sync now.' );
			return self::out( self::WAITING, 'Not yet. They are not on your marketing list.', $lines );
		}
		$status = (string) ( $f['status'] ?? '' );
		if ( 'subscribed' === $status ) {
			$lines[] = array( 'ok', 'Subscribed to marketing: they agreed to offers.' );
			return self::out( self::YES, 'Yes. They agreed to offers.', $lines );
		}
		if ( 'pending' === $status ) {
			if ( ! empty( $f['ticked'] ) ) {
				$lines[] = array( 'warn', 'A confirmation email was sent. They need to press its link.' );
				return self::out( self::WAITING, 'Not yet. They must press the link in the confirmation email.', $lines );
			}
			$lines[] = array( 'no', 'On your marketing list but never asked for offers, so campaigns skip them.' );
			return self::out( self::NO, 'No. They have not asked for offers.', $lines );
		}
		$lines[] = array( 'no', 'Marketing shows them as ' . ( '' === $status ? 'not subscribed' : $status ) . '. They are not emailed again.' );
		return self::out( self::NO, 'No. They are ' . ( 'unsubscribed' === $status ? 'unsubscribed' : 'not subscribed' ) . '.', $lines );
	}

	private static function out( string $state, string $summary, array $lines ): array {
		return array( 'state' => $state, 'summary' => $summary, 'lines' => $lines );
	}
}
