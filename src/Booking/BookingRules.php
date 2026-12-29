<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure validation of a booking request. Settings are passed in (no option reads)
 * so every rule is testable. Returns null when valid, else array(code, message).
 *
 * $cfg: locations (allowed list), require_staff (bool), require_postcode (bool),
 *       phone_valid (callable string->bool), max_items (int).
 */
final class BookingRules {

	const SENTINEL_DOMAIN = 'no-email.invalid';

	public static function validate( array $d, array $cfg ): ?array {
		$cfg    += array( 'locations' => array( 'business' ), 'require_staff' => false, 'require_postcode' => false, 'tax_enabled' => false, 'tax_basis' => 'store', 'max_items' => 20, 'phone_valid' => null );
		$walkin  = ! empty( $d['_staff_entry'] );
		$email   = trim( (string) ( $d['customer_email'] ?? '' ) );
		$phone   = trim( (string) ( $d['customer_phone'] ?? '' ) );
		$alt     = trim( (string) ( $d['customer_alt_phone'] ?? '' ) );
		$valid   = $cfg['phone_valid'] ?? static function ( $p ) { return (bool) preg_match( '/^\+?[0-9 \-]{7,20}$/', $p ); };

		if ( '' === trim( (string) ( $d['customer_name'] ?? '' ) ) ) { return self::err( 'missing_field', 'Enter the customer name.' );
		}
		if ( ! preg_match( '/^[\p{L}\p{M}][\p{L}\p{M}\s.\'’\-]{1,79}$/u', trim( (string) $d['customer_name'] ) ) ) { return self::err( 'invalid_name', 'Enter a valid name using letters only.' );
		}
		// Online customers need an email (login for points, CRM match key); walk-ins need email OR phone.
		if ( ! $walkin && '' === $email ) { return self::err( 'missing_field', 'Enter an email address.' );
		}
		if ( $walkin && '' === $email && '' === $phone ) { return self::err( 'missing_contact', "Enter the customer's email or phone number." );
		}
		if ( '' !== $email && ! self::valid_email( $email ) ) { return self::err( 'invalid_email', 'Enter a valid email address.' );
		}
		if ( '' !== $phone && ! $valid( $phone ) ) { return self::err( 'invalid_phone', 'Enter a valid mobile phone number.' );
		}
		if ( '' !== $alt && ! $valid( $alt ) ) { return self::err( 'invalid_alt_phone', 'Enter a valid alternate phone number.' );
		}

		$mode = (string) ( $d['booking_mode'] ?? '' );
		if ( ! in_array( $mode, array( 'immediate', 'scheduled' ), true ) ) { return self::err( 'invalid_booking_mode', 'Invalid booking mode.' );
		}

		$items = $d['items'] ?? null;
		if ( ! is_array( $items ) || ! $items ) { return self::err( 'empty_cart', 'Add at least one service.' );
		}
		if ( count( $items ) > (int) $cfg['max_items'] ) { return self::err( 'too_many_items', 'Too many services were submitted.' );
		}

		if ( 'scheduled' === $mode ) {
			if ( empty( $d['appointment_date'] ) || empty( $d['appointment_start_time'] ) || ( $cfg['require_staff'] && empty( $d['staff_id'] ) ) ) {
				return self::err( 'missing_schedule', 'Choose a date and time' . ( $cfg['require_staff'] ? ' and a team member.' : '.' ) );
			}
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $d['appointment_date'] );
			if ( ! $date || $date->format( 'Y-m-d' ) !== $d['appointment_date'] ) { return self::err( 'invalid_date', 'Invalid booking date.' );
			}
			if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', (string) $d['appointment_start_time'] ) ) { return self::err( 'invalid_time', 'Invalid booking time.' );
			}
		}

		$locations = (array) $cfg['locations'];
		$loc       = (string) ( $d['service_location'] ?? ( 1 === count( $locations ) ? $locations[0] : 'business' ) );
		if ( ! in_array( $loc, array( 'business', 'customer' ), true ) || ! in_array( $loc, $locations, true ) ) {
			return self::err( 'invalid_service_location', 'The selected service location is not available.' );
		}
		if ( 'customer' === $loc ) {
			$a = (array) ( $d['service_address'] ?? array() );
			if ( '' === trim( (string) ( $a['address_line1'] ?? '' ) ) ||
				'' === trim( (string) ( $a['city'] ?? '' ) ) ) {
				return self::err( 'missing_service_address', 'Enter the full street and city where the service should be provided.' );
			}
			$country = strtoupper( trim( (string) ( $a['country'] ?? '' ) ) );
			if ( ! preg_match( '/^[A-Z]{2}$/D', $country ) ) { return self::err( 'missing_service_country', 'Enter the two-letter country code for the service address.' );
			}
			if ( ( $cfg['require_postcode'] || 'IN' === $country ) && '' === trim( (string) ( $a['postal_code'] ?? '' ) ) ) {
				return self::err( 'missing_service_postcode', 'Enter the PIN / postal code for the service address.' );
			}
			if ( 'IN' === $country && '' !== trim( (string) ( $a['postal_code'] ?? '' ) ) && ! preg_match( '/^[1-9][0-9]{5}$/D', trim( (string) $a['postal_code'] ) ) ) {
				return self::err( 'invalid_service_postcode', 'Enter a valid 6-digit PIN code for the service address.' );
			}
			if ( 'IN' === $country && '' === trim( (string) ( $a['state'] ?? '' ) ) ) {
				return self::err( 'missing_service_state', 'Enter the state for the service address in India.' );
			}
		}
		$billing = (array) ( $d['billing_address'] ?? array() );
		$billing_line = trim( (string) ( $billing['address_line1'] ?? '' ) );
		if ( $billing_line ) {
			$country = strtoupper( trim( (string) ( $billing['country'] ?? '' ) ) );
			if ( '' === trim( (string) ( $billing['city'] ?? '' ) ) || ! preg_match( '/^[A-Z]{2}$/D', $country ) ) {
				return self::err( 'invalid_billing_address', 'Enter the billing city and a two-letter country code.' );
			}
			if ( 'IN' === $country && ( '' === trim( (string) ( $billing['state'] ?? '' ) ) ||
				'' === trim( (string) ( $billing['postal_code'] ?? '' ) ) ) ) {
				return self::err( 'missing_billing_location', 'Enter the billing state and PIN code for India.' );
			}
			if ( 'IN' === $country && ! preg_match( '/^[1-9][0-9]{5}$/D', trim( (string) ( $billing['postal_code'] ?? '' ) ) ) ) {
				return self::err( 'invalid_billing_postcode', 'Enter a valid 6-digit billing PIN code.' );
			}
		}

		// The native FluentCart tax engine cannot locate a tax region without
		// the address required by its basis. Fail before creating a booking:
		// otherwise the order could be created with a misleading zero-tax total.
		if ( ! empty( $cfg['tax_enabled'] ) ) {
			$basis = (string) $cfg['tax_basis'];
			$same = 'customer' === $loc && ! empty( $d['billing_same_as_service'] );
			if ( 'billing' === $basis && ! $same && '' === $billing_line ) {
				return self::err( 'billing_address_required', 'Enter your billing address to calculate the correct tax.' );
			}
			if ( 'shipping' === $basis && 'customer' !== $loc && '' === $billing_line ) {
				return self::err( 'tax_address_required', 'Enter a billing address so the store can calculate tax for this visit.' );
			}
		}
		return null;
	}

	/** An empty email from walk-in entry travels as name@no-email.invalid. */
	public static function is_sentinel( string $email ): bool {
		$e = strtolower( trim( $email ) );
		return '' !== $e && substr( $e, -strlen( '@' . self::SENTINEL_DOMAIN ) ) === '@' . self::SENTINEL_DOMAIN;
	}

	private static function valid_email( string $e ): bool {
		return self::is_sentinel( $e ) || false !== filter_var( $e, FILTER_VALIDATE_EMAIL );
	}

	private static function err( string $code, string $msg ): array { return array( $code, $msg ); }
}
