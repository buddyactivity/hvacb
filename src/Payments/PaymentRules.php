<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure payment rules for a booking: which ways of paying are offered, whether a chosen one is valid,
 * when an unpaid hold ends, and when a booking should be released. No WordPress, no database.
 *
 * Settings keys (see PaymentSettings): pay_at_visit_enabled, upi_enabled, upi_id, payee_name, bank_enabled, bank_details, hold_minutes.
 * The caller must include ctx.native_gateways (the read-only FluentCart enabled registry).
 * The caller may include ctx.online_ready (BookingPaymentHandoff::is_offerable()); it defaults to off.
 */
final class PaymentRules {

	const AT_VISIT = 'pay_at_visit';
	const UPI      = 'upi';
	const BANK     = 'bank';
	const ONLINE   = 'online'; // card/UPI/wallet through a FluentCart gateway
	const NONE     = 'none'; // nothing to pay (zero total, or an enquiry with no order yet)

	/**
	 * Methods offered for this booking, in display order.
	 *
	 * @param array $s   settings
	 * @param array $ctx total_minor, currency, is_enquiry, native_gateways, online_ready
	 * @return string[]
	 */
	public static function allowed( array $s, array $ctx ): array {
		if ( ! empty( $ctx['is_enquiry'] ) || (int) ( $ctx['total_minor'] ?? 0 ) <= 0 ) {
			return array( self::NONE );
		}
		// FluentCart's admin Create Order API always uses offline_payment.
		// A disabled/unregistered Cash/offline gateway blocks paid booking creation.
		$native = (array) ( $ctx['native_gateways'] ?? array() );
		if ( empty( $native['offline_payment'] ) ) {
			return array();
		}
		$out = array();
		// Online first: it settles immediately, so it is the simplest outcome for
		// both sides. Offered only when a gateway is genuinely ready AND the owner
		// has switched it on — ctx.online_ready carries both, and its absence means
		// no, so every existing caller keeps its current behaviour.
		if ( ! empty( $ctx['online_ready'] ) ) {
			$out[] = self::ONLINE;
		}
		// Manual UPI booking uses the native offline order and does NOT enter
		// FluentCart's separate upi_manual storefront checkout gateway.
		if ( ! empty( $s['upi_enabled'] ) && '' !== UpiRules::normalize_vpa( (string) ( $s['upi_id'] ?? '' ) ) ) {
			$out[] = self::UPI;
		}
		if ( ! empty( $s['bank_enabled'] ) && '' !== trim( (string) ( $s['bank_details'] ?? '' ) ) ) {
			$out[] = self::BANK;
		}
		if ( ! empty( $s['pay_at_visit_enabled'] ) ) {
			$out[] = self::AT_VISIT;
		}
		// Empty means no configured native manual gateway: fail closed rather
		// than silently offering Pay at Visit against the owner's disabled choice.
		return $out;
	}

	/** Non-financial label for the selected manual payment method in the native order note. */
	public static function order_note_label( string $method ): string {
		$labels = array(
			self::UPI => 'UPI transfer (customer to pay manually)',
			self::BANK => 'Bank transfer (customer to pay manually)',
			self::AT_VISIT => 'Pay at the visit (no payment collected at booking)',
			self::ONLINE => 'Online payment (customer sent to the payment gateway; no payment collected yet)',
		);
		return $labels[ $method ] ?? '';
	}

	/** The chosen method if it is offered; the only offered one if the customer sent nothing; otherwise ''. */
	public static function choose( string $requested, array $allowed ): string {
		if ( in_array( self::NONE, $allowed, true ) ) {
			return self::NONE;
		}
		if ( in_array( $requested, $allowed, true ) ) {
			return $requested;
		}
		return ( '' === $requested && 1 === count( $allowed ) ) ? $allowed[0] : '';
	}

	/**
	 * Methods where the customer reports paying by hand, so staff must verify it.
	 *
	 * Online is deliberately NOT one of these: a gateway confirms its own
	 * payment through a webhook, so there is nothing for a customer to report
	 * and nothing for staff to attest. Keeping online out of here is what stops
	 * an "I have paid" claim being accepted against a gateway booking, and what
	 * stops the advance rules applying to it.
	 */
	public static function is_prepaid( string $method ): bool {
		return self::UPI === $method || self::BANK === $method;
	}

	/** True when the customer pays before the visit, so an unpaid booking must not hold its slot forever. */
	public static function holds_slot( string $method ): bool {
		return self::is_prepaid( $method ) || self::ONLINE === $method;
	}

	/** UTC "Y-m-d H:i:s" when an unpaid UPI, bank or online hold ends, or null for no automatic release. */
	public static function hold_expiry( string $method, int $now_ts, int $minutes ) {
		if ( ! self::holds_slot( $method ) || $minutes <= 0 ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $now_ts + $minutes * 60 );
	}

	/**
	 * True when an unpaid hold has run out and the booking may be released.
	 * Never releases anything the customer has reported paying, anything already paid, or work already started.
	 */
	public static function should_release( array $b, string $now_utc ): bool {
		if ( ! self::holds_slot( (string) ( $b['payment_method'] ?? '' ) ) || empty( $b['payment_hold_expires_at'] ) ) {
			return false;
		}
		// Trial or free initial subscription invoices never reserve a service slot.
		if ( (int) ( $b['total_minor'] ?? 0 ) <= 0 ) { return false;
		}
		if ( 'success' !== (string) ( $b['status'] ?? '' ) || 'not_started' !== (string) ( $b['fulfilment_status'] ?? '' ) || ! empty( $b['is_test'] ) ) {
			return false;
		}
		// A customer report is pending review, or a staff member accepted it but
		// native FluentCart settlement has not yet been reconciled. Never release
		// such a booking merely because its original unpaid hold expires.
		if ( (int) ( $b['paid_minor'] ?? 0 ) > 0 || in_array( (string) ( $b['payment_evidence_status'] ?? '' ), array( 'reported', 'accepted' ), true ) ) {
			return false;
		}
		return (string) $b['payment_hold_expires_at'] <= $now_utc;
	}

	/** Settings with defaults applied and values coerced. */
	public static function normalize( array $raw ): array {
		$vpa  = UpiRules::normalize_vpa( (string) ( $raw['upi_id'] ?? '' ) );
		$bank = substr( trim( str_replace( "\r", '', (string) ( $raw['bank_details'] ?? '' ) ) ), 0, 1000 );
		return array_merge( PartialPayments::config( $raw ), array(
			'pay_at_visit_enabled' => array_key_exists( 'pay_at_visit_enabled', $raw ) ? ( empty( $raw['pay_at_visit_enabled'] ) ? 0 : 1 ) : 1,
			'upi_enabled'          => ! empty( $raw['upi_enabled'] ) && '' !== $vpa ? 1 : 0,
			'upi_id'               => $vpa,
			'upi_qr_attachment_id' => max( 0, (int) ( $raw['upi_qr_attachment_id'] ?? 0 ) ),
			'upi_phone'            => substr( preg_replace( '/[^+0-9]/', '', (string) ( $raw['upi_phone'] ?? '' ) ), 0, 20 ),
			'payee_name'           => trim( (string) ( $raw['payee_name'] ?? '' ) ),
			'bank_enabled'         => ! empty( $raw['bank_enabled'] ) && '' !== $bank ? 1 : 0,
			'bank_details'         => $bank,
			'hold_minutes'         => max( 0, min( 10080, (int) ( $raw['hold_minutes'] ?? 0 ) ) ),
			// How long the time is held while a customer pays online. Separate from the
			// UPI and bank hold above, which is about a customer paying by hand later.
			'online_hold_minutes'  => max( 5, min( 60, (int) ( $raw['online_hold_minutes'] ?? 10 ) ) ),
			// The ?? belongs in BOTH branches. Without it, settings that carry no
			// payment_report_policy passed the in_array check on the defaulted
			// value and then read the missing key, yielding '' rather than
			// 'manual' — an undefined-key warning and a policy no comparison
			// matches. Fixed 27 Oct 2026; see the normalize() assertions.
			'payment_report_policy' => in_array( (string) ( $raw['payment_report_policy'] ?? 'manual' ), array( 'automatic', 'one_tap', 'timed', 'manual' ), true ) ? (string) ( $raw['payment_report_policy'] ?? 'manual' ) : 'manual',
			'payment_review_delay_hours' => max( 1, min( 168, (int) ( $raw['payment_review_delay_hours'] ?? 12 ) ) ),
			// Fresh tenants start automation-first; existing tenants retain manual behavior until they opt in.
			'final_payment_policy' => in_array( (string) ( $raw['final_payment_policy'] ?? ( isset( $raw['payment_report_policy'] ) ? 'manual' : 'automatic' ) ), array( 'automatic', 'one_tap', 'timed', 'manual' ), true )
				? (string) ( $raw['final_payment_policy'] ?? ( isset( $raw['payment_report_policy'] ) ? 'manual' : 'automatic' ) ) : 'manual',
			'final_payment_delay_minutes' => max( 1, min( 1440, (int) ( $raw['final_payment_delay_minutes'] ?? 60 ) ) ),
			'assigned_staff_cash_links' => ! empty( $raw['assigned_staff_cash_links'] ) ? 1 : 0,
		) );
	}
}
