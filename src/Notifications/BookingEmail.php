<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Customer emails about a booking: when each is sent and when a reminder is due. What each one says lives in
 * EmailCopy and how it looks in EmailKit. Pure: no WordPress calls beyond translation.
 */
final class BookingEmail {

	const KINDS = array( 'enquiry_received', 'request_received', 'confirmed', 'declined', 'rescheduled', 'cancelled', 'reminder_24h', 'reminder_same_day', 'completed', 'points_earned', 'no_show', 'invoice', 'payment_received', 'payment_due', 'payment_failed', 'refunded' );

	/** Emails that stay off until the owner turns them on: they can land badly if the customer had a good reason. */
	const OFF_BY_DEFAULT = array( 'no_show' );

	/** Reminder windows, in seconds before the visit. A reminder is sent once, inside its window. */
	const WINDOWS = array( 'reminder_24h' => array( 86400, 72000 ), 'reminder_same_day' => array( 10800, 3600 ) );

	/**
	 * Is a reminder due now? Inside its window, and the booking was made before the window opened
	 * (a booking made this morning is not told "see you tomorrow").
	 */
	public static function reminder_due( string $kind, int $starts_ts, int $created_ts, int $now ): bool {
		if ( ! isset( self::WINDOWS[ $kind ] ) || $starts_ts < 1 ) {
			return false;
		}
		list( $opens, $closes ) = self::WINDOWS[ $kind ];
		$open_ts = $starts_ts - $opens;
		return $now >= $open_ts && $now < $starts_ts - $closes && $created_ts <= $open_ts;
	}

	/** Hours ahead of the visit when an unpaid balance is first mentioned. */
	const DUE_AHEAD_HOURS = 48;

	/**
	 * Does this booking owe money that is worth a reminder? A real order with a balance, nothing waiting for
	 * review, and either the visit is close or it has happened. Never for enquiries, tests, or plan-covered visits.
	 */
	public static function payment_due( array $b, int $now ): bool {
		if ( 'success' !== ( $b['status'] ?? '' ) || ! empty( $b['is_enquiry'] ) || ! empty( $b['is_test'] ) || 'reported' === ( $b['payment_evidence_status'] ?? 'none' ) ) {
			return false;
		}
		if ( ! in_array( $b['payment_state'] ?? '', array( 'unpaid', 'partial' ), true ) || self::amount_due( $b ) < 1 ) {
			return false;
		}
		if ( 'completed' === ( $b['fulfilment_status'] ?? '' ) ) {
			return true;
		}
		$starts = ! empty( $b['starts_at_utc'] ) ? strtotime( $b['starts_at_utc'] . ' UTC' ) : 0;
		return 'confirmed' === ( $b['confirmation_status'] ?? '' ) && $starts > $now && $starts <= $now + self::DUE_AHEAD_HOURS * 3600;
	}

	/** Minor units still to pay. */
	public static function amount_due( array $b ): int {
		return max( 0, (int) ( $b['total_minor'] ?? 0 ) - (int) ( $b['paid_minor'] ?? 0 ) );
	}

	/** Which email a new booking gets. */
	public static function kind_for_new( array $b ): string {
		if ( ! empty( $b['is_enquiry'] ) ) {
			return 'enquiry_received';
		}
		return 'requested' === ( $b['confirmation_status'] ?? '' ) ? 'request_received' : 'confirmed';
	}

	/**
	 * The two satisfaction codes, as a card in the same layout. Used when an approved design replaced the standard
	 * wording and the codes still have to reach the customer: it is appended as its own centred block.
	 */
	public static function satisfaction_block( array $sat ): string {
		$brand = EmailCopy::brand( array() );
		return EmailKit::standalone( EmailKit::fragment( array( 'headline' => '', 'codes' => EmailCopy::codes( $sat ) ), $brand ), $brand, false );
	}

	/**
	 * @param array $v name, business, phone, reference, services (text), when (text or ''), where (text or ''), map (url or ''),
	 *                 staff (text or ''), total (text), paid (text), refunded (text), link (url or ''), word (lower-case booking word),
	 *                 saved (text or '': what rewards took off or gave free)
	 * @return array{subject:string,html:string,spec:array}|null html is an EmailKit fragment; TransactionalLayout::wrap puts it in the shell
	 */
	public static function build( $kind, array $v ): ?array {
		$mail = EmailCopy::booking( (string) $kind, $v );
		if ( ! $mail ) {
			return null;
		}
		return array( 'subject' => $mail['subject'], 'html' => EmailKit::fragment( $mail['spec'], EmailCopy::brand( $v ) ), 'spec' => $mail['spec'] );
	}
}
