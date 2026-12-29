<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: when staff type a phone number or email for a booking, say whether that person has booked before.
 * Works on past booking rows (newest first). Placeholder emails made for walk-ins are never shown as an email.
 */
final class CustomerMatch {

	/**
	 * The whole address (building, street, city, state, PIN, country). If the newest booking left the street empty,
	 * the street from an earlier booking at the same building is used, so one incomplete entry never hides it.
	 *
	 * @param array   $a    decoded service address of the newest booking that has one
	 * @param array[] $rows this customer's bookings, newest first
	 * @return array<string,string>
	 */
	private static function full_address( array $a, array $rows ): array {
		$out = array();
		foreach ( array( 'address_line1', 'address_line2', 'city', 'state', 'postal_code', 'country' ) as $k ) {
			$out[ $k ] = isset( $a[ $k ] ) ? (string) $a[ $k ] : '';
		}
		if ( '' === trim( $out['address_line2'] ) ) {
			foreach ( $rows as $r ) {
				$b = json_decode( (string) ( $r['service_address'] ?? '' ), true );
				if ( is_array( $b ) && ! empty( $b['address_line2'] ) && 0 === strcasecmp( trim( (string) ( $b['address_line1'] ?? '' ) ), trim( $out['address_line1'] ) ) ) {
					$out['address_line2'] = (string) $b['address_line2'];
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * @param array[] $rows   bookings, newest first: customer_name, customer_email, customer_phone, service_address, status, is_test, created_at
	 * @param string  $email  typed email, lower case, or ''
	 * @param string  $phone  typed phone in stored form, or ''
	 * @return array|null name, email, phone, address, bookings, last_on, by ('email', 'phone' or 'both')
	 */
	public static function summarise( array $rows, string $email, string $phone ): ?array {
		$mine = array();
		$by   = array();
		foreach ( $rows as $r ) {
			if ( ! empty( $r['is_test'] ) || 'failed' === ( $r['status'] ?? '' ) ) {
				continue;
			}
			$e = '' !== $email && strtolower( (string) $r['customer_email'] ) === $email;
			$p = '' !== $phone && (string) $r['customer_phone'] === $phone;
			// An entered email wins over a shared phone. Do not combine
			// another person's name/address/history into an email match.
			// With no email, staff may explicitly inspect a phone-only match.
			if ( ( '' !== $email && $e ) || ( '' === $email && $p ) ) {
				$mine[] = $r;
				$by[ $e && $p ? 'both' : ( $e ? 'email' : 'phone' ) ] = true;
			}
		}
		if ( ! $mine ) {
			return null;
		}
		$last = $mine[0];
		$addr = array();
		foreach ( $mine as $r ) {
			$a = json_decode( (string) ( $r['service_address'] ?? '' ), true );
			if ( is_array( $a ) && ! empty( $a['address_line1'] ) ) {
				$addr = self::full_address( $a, $mine );
				break;
			}
		}
		$mail = (string) $last['customer_email'];
		foreach ( $mine as $r ) {
			if ( ! BookingRules::is_sentinel( (string) $r['customer_email'] ) && '' !== trim( (string) $r['customer_email'] ) ) {
				$mail = strtolower( (string) $r['customer_email'] );
				break;
			}
			$mail = '';
		}
		return array(
			'name' => (string) $last['customer_name'], 'email' => $mail, 'phone' => (string) $last['customer_phone'], 'address' => $addr,
			'bookings' => count( $mine ), 'last_on' => substr( (string) $last['created_at'], 0, 10),
			'by' => isset( $by['both'] ) || ( isset( $by['email'] ) && isset( $by['phone'] ) ) ? 'both' : (string) key( $by ),
		);
	}
}
