<?php
namespace HVACB\Payments;

use HVACB\Booking\BookingMath;
use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingService;
use HVACB\Booking\EnquiryRules;
use HVACB\Catalogue\LineResolver;
use HVACB\Commerce\SubscriptionCartRules;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** WordPress side of paying for a booking: check the choice, remember it, build what the customer sees, take "I have paid". */
final class PaymentChoice {

	/** What the booking form needs to know to show the choices. No UPI ID or bank details: those are only shown after booking. */
	public static function client_config(): array {
		$s       = PaymentSettings::get();
		$allowed = PaymentRules::allowed( $s, array(
			'total_minor'    => 1,
			'currency'       => Currency::code(),
			'is_enquiry'     => false,
			'native_gateways'=> GatewayAvailability::enabled(),
			'online_ready'   => BookingPaymentHandoff::is_offerable(),
		) );
		return array(
			// Online is one choice, not three: the provider is chosen on
			// FluentCart's own checkout, which is the page that controls it.
			'online'   => in_array( PaymentRules::ONLINE, $allowed, true ),
			'upi'      => in_array( PaymentRules::UPI, $allowed, true ),
			'bank'     => in_array( PaymentRules::BANK, $allowed, true ),
			'visit'    => in_array( PaymentRules::AT_VISIT, $allowed, true ),
			'currency' => Currency::code(),
			'partial'  => PartialPayments::config( $s ),
		);
	}

	/**
	 * The method to store for this request: 'online', 'upi', 'bank', 'pay_at_visit', or '' when there is nothing to pay.
	 *
	 * @param array $items the booking's selected items (resolved here to get the price)
	 * @return string|\WP_Error
	 */
	public static function validate( string $requested, array $items ) {
		$lines = array();
		$res   = new LineResolver();
		foreach ( $items as $sel ) {
			$line = $res->resolve( (array) $sel );
			if ( is_wp_error( $line ) ) {
				return ''; // the booking itself will report the problem
			}
			$lines[] = $line;
		}
		if ( ! $lines ) {
			return '';
		}
		$enquiry = EnquiryRules::applies( BookingMath::has_estimate( $lines ), false, BookingService::settings() );
		// A recurring subscription has its own billing; it is never paid for online while booking.
		$kind      = SubscriptionCartRules::classify( $lines );
		$recurring = ! is_wp_error( $kind ) && ! empty( $kind['recurring'] );
		$allowed = PaymentRules::allowed( PaymentSettings::get(), array(
			'total_minor' => BookingMath::subtotal( $lines ),
			'currency' => Currency::code(),
			'is_enquiry' => $enquiry,
			'native_gateways' => GatewayAvailability::enabled(),
			// Re-checked here, not taken from the browser: a gateway can stop
			// being ready between rendering the form and submitting it.
			'online_ready' => ! $recurring && BookingPaymentHandoff::is_offerable(),
		) );
		if ( ! $allowed ) {
			return new \WP_Error( 'payment_unavailable', __( 'No booking payment methods are currently available. Please contact the business.', 'hvacb' ), array( 'status' => 409 ) );
		}
		$chosen  = PaymentRules::choose( sanitize_key( $requested ), $allowed );
		if ( '' === $chosen ) {
			return new \WP_Error( 'invalid_payment_method', __( 'Please choose how you would like to pay.', 'hvacb' ), array( 'status' => 400 ) );
		}
		return PaymentRules::NONE === $chosen ? '' : $chosen;
	}

	/**
	 * True when, by the server's own sums, nothing is left to pay for this cart: the plan cover plus the customer's chosen rewards take it all.
	 * Used only to let a booking arrive with no payment method. Anything uncertain answers false, which keeps the normal "choose how to pay" rule.
	 */
	public static function zero_due( array $body, string $email ): bool {
		try {
			$ctx = \HVACB\Loyalty\BookingLoyalty::context( $email );
			if ( empty( $ctx['verified'] ) ) {
				return false;
			}
			$res   = new LineResolver();
			$lines = array();
			foreach ( (array) ( $body['items'] ?? array() ) as $sel ) {
				$line = $res->resolve( (array) $sel );
				if ( is_wp_error( $line ) ) {
					return false;
				}
				$lines[] = $line;
			}
			if ( ! $lines ) {
				return false;
			}
			$kind = SubscriptionCartRules::classify( $lines );
			if ( is_wp_error( $kind ) || ! empty( $kind['recurring'] ) ) {
				return false;
			}
			if ( EnquiryRules::applies( BookingMath::has_estimate( $lines ), false, BookingService::settings() ) ) {
				return false;
			}
			$lines    = \HVACB\Loyalty\FirstBookingOffer::append( $lines, $email, $res, false, false );
			$subtotal = BookingMath::subtotal( $lines );
			if ( $subtotal <= 0 ) {
				return true;
			}
			$cover = 0;
			$eid   = absint( $body['plan_entitlement_id'] ?? 0 );
			if ( $eid > 0 ) {
				$mine = false;
				foreach ( \HVACB\Plans\PlanService::customer_views( $email, (int) $ctx['user'], \HVACB\Support\PhoneNormalizer::normalize( (string) ( $body['customer_phone'] ?? '' ) ) ) as $v ) {
					if ( (int) $v['id'] === $eid ) {
						$mine = true;
						break;
					}
				}
				if ( ! $mine ) {
					return false;
				}
				$q = \HVACB\Plans\PlanService::quote( $eid, $lines, \HVACB\Plans\PlanService::context( $body, false ) );
				if ( is_wp_error( $q ) ) {
					return false;
				}
				$cover = (int) $q['cover_minor'];
			}
			$lq   = \HVACB\Loyalty\BookingLoyalty::quote( $ctx, $lines, $cover, absint( $body['redeem_points'] ?? 0 ), \HVACB\Loyalty\BookingLoyalty::clean_ids( $body['reward_ids'] ?? array() ) );
			$disc = max( $cover, (int) $lq['total_discount_minor'] );
			return $subtotal - min( $subtotal, $disc ) <= 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Invalid partial requests are blocked before creating the booking/order. */
	public static function validate_intent( string $method, string $choice, $custom_major ) {
		if ( '' === $choice ) { $choice = 'full';
		}
		if ( ! in_array( $choice, array( 'full', 'partial' ), true ) ) {
			return new \WP_Error( 'invalid_payment_choice', __( 'Choose to pay in full or pay an advance.', 'hvacb' ), array( 'status' => 400 ) );
		}
		// Online is full-amount only. FluentCart's payment page for an existing
		// order charges that order's whole total, so an advance taken there
		// would overcharge. The form does not offer the choice; this refuses it
		// if it arrives anyway.
		if ( PaymentRules::ONLINE === $method ) {
			if ( 'partial' === $choice ) {
				return new \WP_Error( 'advance_unavailable', __( 'Paying an advance online is not available. Choose UPI or bank transfer to pay an advance.', 'hvacb' ), array( 'status' => 400 ) );
			}
			return 'full';
		}
		$s = PaymentSettings::get();
		if ( 'partial' === $choice && ( ! PaymentRules::is_prepaid( $method ) || empty( $s['partial_enabled'] ) ) ) {
			return new \WP_Error( 'advance_unavailable', __( 'Paying an advance is not available for this payment method.', 'hvacb' ), array( 'status' => 400 ) );
		}
		if ( 'partial' === $choice && ! empty( $s['partial_editable'] ) && null !== $custom_major && '' !== (string) $custom_major &&
			( ! is_numeric( $custom_major ) || (float) $custom_major <= 0 ) ) {
			return new \WP_Error( 'invalid_advance', __( 'Enter a valid advance amount greater than zero.', 'hvacb' ), array( 'status' => 400 ) );
		}
		return $choice;
	}

	/** Persist intended amount, not a payment receipt, after native order totals settle. */
	public static function record( array $b, string $method, string $choice = 'full', $custom_major = null, bool $recurring = false ): array {
		if ( '' === $method || '' !== (string) ( $b['payment_method'] ?? '' ) || ! empty( $b['is_enquiry'] ) || ( ! $recurring && (int) $b['total_minor'] - (int) $b['paid_minor'] <= 0 ) ) {
			return $b;
		}
		$repo = new BookingRepository();
		$settings = PaymentSettings::get();
		$total = max( 0, (int) $b['total_minor'] - (int) $b['paid_minor'] );
		$desired = 0;
		$actual_choice = 'full';
		if ( PaymentRules::is_prepaid( $method ) ) {
			$desired = PartialPayments::planned_minor( $total, $choice, $custom_major, $settings, Currency::decimals() );
			if ( 'partial' === $choice && $desired > 0 && $desired < $total ) { $actual_choice = 'partial';
			}
		} elseif ( PaymentRules::ONLINE === $method ) {
			// The gateway can only take the whole outstanding amount, so the
			// intended amount is never a fraction of it.
			$desired = $total;
		}
		if ( PaymentRules::ONLINE === $method ) {
			// Pay now has its own, shorter hold. BookingService already started the
			// clock when it created the placeholder; keep that moment rather than
			// restarting it here.
			$expires = ! empty( $b['payment_hold_expires_at'] )
				? (string) $b['payment_hold_expires_at']
				: PaymentRules::hold_expiry( $method, time(), OnlineHold::minutes( $settings ) );
		} else {
			$expires = PaymentRules::hold_expiry( $method, time(), (int) $settings['hold_minutes'] );
		}
		$repo->update( (int) $b['id'], array(
			'payment_method'          => $method,
			'payment_choice'          => $actual_choice,
			'payment_due_now_minor'   => $desired,
			'payment_hold_expires_at' => ( $recurring || $total <= 0 ) ? null : $expires,
		) );
		$updated = $repo->find( (int) $b['id'] ) ?: $b;
		if ( $desired > 0 ) {
			\HVACB\Automation\WorkflowEvents::log( $updated, 'payment_intent_selected',
				'Customer payment plan selected',
				( 'partial' === $actual_choice ? 'Advance' : 'Full amount' ) . ' intended: '
					. Currency::format( $desired, (string) $b['currency'] )
					. '. This is not money received.',
				(string) $updated['booking_id'] );
		}
		do_action( 'hvacb_booking_payment_plan_selected', $updated );
		return $updated;
	}

	/**
	 * What a UPI or bank payment plan expects next: the advance still unpaid (or the whole balance for a full-payment plan),
	 * and the order-payment method that matches. 'minor' is 0 when there is no such plan or nothing left to collect.
	 * Used to fill in the team's "payment received" forms so nobody has to remember the amount.
	 */
	public static function expected( array $b ): array {
		$map    = array( 'upi' => 'upi_manual', 'bank' => 'bank_transfer' );
		$method = (string) ( $b['payment_method'] ?? '' );
		$due    = max( 0, (int) $b['total_minor'] - (int) $b['paid_minor'] );
		if ( ! isset( $map[ $method ] ) || $due < 1 ) {
			return array( 'minor' => 0, 'method' => '' );
		}
		$planned = (int) ( $b['payment_due_now_minor'] ?? 0 );
		$want    = 'partial' === (string) ( $b['payment_choice'] ?? '' ) && $planned > 0 ? max( 0, $planned - (int) $b['paid_minor'] ) : $due;
		return array( 'minor' => min( $want, $due ), 'method' => $map[ $method ] );
	}

	public static function due_minor( array $b ): int {
		return max( 0, (int) $b['total_minor'] - (int) $b['paid_minor'] );
	}

	/** Proof, shown only on the confirmation screen, that this browser made the booking. */
	public static function token( array $b ): string {
		return substr( hash_hmac( 'sha256', 'pay|' . (int) $b['id'] . '|' . $b['booking_id'], wp_salt( 'auth' ) ), 0, 32 );
	}

	/** What the confirmation screen shows about paying; null when nothing is owed. */
	public static function summary( array $b ): ?array {
		$method = (string) ( $b['payment_method'] ?? '' );
		$due    = self::due_minor( $b );
		if ( '' === $method || $due <= 0 ) {
			return null;
		}
		if ( PaymentRules::ONLINE === $method ) {
			// Always the whole outstanding amount; there is no advance to honour.
			$to_pay = $due;
		} elseif ( PaymentRules::is_prepaid( $method ) ) {
			$to_pay = min( $due, max( 0, (int) ( $b['payment_due_now_minor'] ?? 0 ) ) );
			// A v7 booking had no intended amount; retain a readable summary.
			if ( $to_pay < 1 ) { $to_pay = $due;
			}
		} else {
			$to_pay = 0;
		}
		$out = array(
			'method' => $method,
			'due' => Currency::format( $to_pay > 0 ? $to_pay : $due, $b['currency'] ),
			'order_total' => Currency::format( (int) $b['total_minor'], $b['currency'] ),
			'paying_now' => Currency::format( $to_pay, $b['currency'] ),
			'remaining_after_confirmation' => Currency::format( max( 0, $due - $to_pay ), $b['currency'] ),
			'actual_outstanding' => Currency::format( $due, $b['currency'] ),
			'choice' => (string) ( $b['payment_choice'] ?? 'full' ),
		);
		if ( PaymentRules::ONLINE === $method ) {
			$s = PaymentSettings::get();
			// No account details and no "I have paid": the gateway reports its
			// own result. The token lets this browser ask for the handoff URL,
			// which is built server-side from the order, never from here.
			$out += array(
				'token' => self::token( $b ),
				'hold'  => ! empty( $b['payment_hold_expires_at'] ) ? OnlineHold::minutes( $s ) : 0,
			);
		}
		if ( PaymentRules::UPI === $method ) {
			$s = PaymentSettings::get();
			$out += array(
				'vpa'    => $s['upi_id'],
				'payee'  => PaymentSettings::payee( $s ),
				'phone'  => '' !== $s['upi_phone'] ? $s['upi_phone'] : \HVACB\Core\BusinessContext::get()->getPhone(),
				'qr_url' => ! empty( $s['upi_qr_attachment_id'] ) ? ( wp_get_attachment_image_url( (int) $s['upi_qr_attachment_id'], 'medium' ) ?: '' ) : '',
				'link'   => UpiRules::link( $s['upi_id'], PaymentSettings::payee( $s ), $to_pay, $b['currency'], $b['booking_id'], Currency::decimals( $b['currency'] ) ),
				'token'  => self::token( $b ),
				'hold'   => ! empty( $b['payment_hold_expires_at'] ) ? (int) $s['hold_minutes'] : 0,
			);
		}
		if ( PaymentRules::BANK === $method ) {
			$s    = PaymentSettings::get();
			$out += array(
				'details' => $s['bank_details'],
				'token'   => self::token( $b ),
				'hold'    => ! empty( $b['payment_hold_expires_at'] ) ? (int) $s['hold_minutes'] : 0,
			);
		}
		return $out;
	}

	/** The customer says they paid, from their own confirmation screen. Staff still check their account and press Accept payment. */
	public static function report( string $reference, string $token ) {
		$repo = new BookingRepository();
		$b    = $repo->find_by_public_id( $reference );
		if ( ! $b || ! hash_equals( self::token( $b ), $token ) ) {
			return new \WP_Error( 'not_found', __( 'We could not find that booking.', 'hvacb' ), array( 'status' => 404 ) );
		}
		return self::mark_reported( $b );
	}

	/**
	 * A team member passes on that the customer says they paid (told in person, by phone or by message). It is the same
	 * record as the customer's own "I have paid": the owner's Payments settings decide what happens next, and the owner
	 * still checks the account and presses Accept payment. The caller has already checked the person may act on this booking.
	 */
	public static function report_by_team( int $booking_id, int $actor ) {
		$repo = new BookingRepository();
		$b    = $repo->find( $booking_id );
		if ( ! $b ) {
			return new \WP_Error( 'not_found', __( 'We could not find that booking.', 'hvacb' ), array( 'status' => 404 ) );
		}
		$was = (string) $b['payment_evidence_status'];
		$res = self::mark_reported( $b );
		if ( true === $res && ! in_array( $was, array( 'reported', 'accepted' ), true ) ) {
			$fresh = $repo->find( $booking_id ) ?: $b;
			\HVACB\Automation\WorkflowEvents::log( $fresh, 'payment_reported_by_team', 'Team member reported the customer paid',
				'User #' . $actor . ' passed on that the customer says they paid. It is not verified until the owner accepts it.',
				(string) ( $fresh['payment_reported_at'] ?? '' ) );
		}
		return $res;
	}

	/** One rule set and one record, shared by the customer's tap and the team's report. */
	private static function mark_reported( array $b ) {
		$repo = new BookingRepository();
		if ( ! PaymentRules::is_prepaid( (string) $b['payment_method'] ) || 'success' !== $b['status'] || self::due_minor( $b ) <= 0 || ! empty( $b['is_test'] ) ) {
			return new \WP_Error( 'nothing_to_report', __( 'There is no payment to report for this booking.', 'hvacb' ), array( 'status' => 409 ) );
		}
		if ( in_array( (string) $b['payment_evidence_status'], array( 'reported', 'accepted' ), true ) ) {
			return true; // repeated customer tap must not create another payment claim
		}
		if ( 'partial' === (string) ( $b['payment_choice'] ?? '' ) &&
			(int) ( $b['payment_due_now_minor'] ?? 0 ) > 0 &&
			(int) $b['paid_minor'] >= (int) $b['payment_due_now_minor'] ) {
			return new \WP_Error( 'advance_already_paid', __( 'The selected advance has already been recorded. You can pay the remaining balance through the business.', 'hvacb' ), array( 'status' => 409 ) );
		}
		$now = time();
		$intended = min( self::due_minor( $b ), max( 0, (int) ( $b['payment_due_now_minor'] ?? 0 ) ) );
		if ( $intended < 1 ) { $intended = self::due_minor( $b ); // older booking fallback
		}
		$repo->update( (int) $b['id'], array(
			'payment_evidence_status' => 'reported',
			'payment_reported_minor'  => $intended,
			'payment_reported_method' => PaymentRules::BANK === $b['payment_method'] ? 'bank_transfer' : 'upi_manual',
			'payment_reported_at'     => gmdate( 'Y-m-d H:i:s', $now ),
			'payment_review_due_at'   => gmdate( 'Y-m-d H:i:s', $now + DAY_IN_SECONDS ),
		) );
		do_action( 'hvacb_payment_reported', $repo->find( (int) $b['id'] ) );
		return true;
	}
}
