<?php
namespace HVACB\Identity;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only booking prefill for a customer whose email was just verified.
 *
 * FluentCart is the single source: the customer record gives the name, and its
 * saved addresses give the service address (the "shipping" type) and the billing
 * address. Bit CRM is only ever written to, never read back. Where FluentCart has
 * nothing (for example the phone number, which it does not keep on the customer),
 * the customer's own earlier verified bookings fill the gap.
 *
 * IMPORTANT: the caller must authorize ownership of the email with a recent,
 * browser-bound booking OTP or a matching logged-in account.
 * Never accept a phone as proof of identity; never mutate anything here.
 */
final class VerifiedBookingPrefill {
	public static function read( string $email ): array {
		$email = strtolower( trim( sanitize_email( $email ) ) );
		if ( ! is_email( $email ) ) {
			return array( 'profile' => array(), 'addresses' => array() );
		}
		$profile   = array();
		$addresses = array();

		// 1. FluentCart: the customer and the most recently used address of each type.
		global $wpdb;
		$customer = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, first_name, last_name FROM {$wpdb->prefix}fct_customers WHERE email = %s LIMIT 1",
			$email
		), ARRAY_A );
		if ( $customer ) {
			$name = trim( sanitize_text_field( trim( (string) $customer['first_name'] . ' ' . (string) $customer['last_name'] ) ) );
			// An order made without a name stores the email as the name; that is not a name.
			if ( '' !== $name && ! is_email( $name ) ) {
				$profile['name'] = $name;
			}
			foreach ( array( 'shipping' => 'service', 'billing' => 'billing' ) as $type => $kind ) {
				$rows8 = $wpdb->get_results( $wpdb->prepare(
					"SELECT address_1, address_2, city, state, postcode, country
					   FROM {$wpdb->prefix}fct_customer_addresses
					  WHERE customer_id = %d AND type = %s AND status = 'active' AND address_1 <> ''
					  ORDER BY id DESC LIMIT 8",
					(int) $customer['id'], $type
				), ARRAY_A );
				$row = self::best( (array) $rows8 );
				if ( $row ) {
					$addresses[ $kind ] = self::safe_address( array(
						'address_line1' => $row['address_1'], 'address_line2' => $row['address_2'],
						'city' => $row['city'], 'state' => $row['state'],
						'postal_code' => $row['postcode'], 'country' => $row['country'],
					) );
				}
			}
		}

		// 2. This customer's own verified bookings fill whatever is still missing.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT customer_name, customer_phone, customer_alt_phone, service_address, billing_address
			   FROM {$wpdb->prefix}hvacb_bookings
			  WHERE customer_email = %s AND email_verified = 1 AND is_test = 0
			    AND status = 'success'
			  ORDER BY id DESC LIMIT 10",
			$email
		), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( empty( $profile['name'] ) && ! empty( $row['customer_name'] ) ) {
				$profile['name'] = sanitize_text_field( (string) $row['customer_name'] );
			}
			if ( empty( $profile['phone'] ) && ! empty( $row['customer_phone'] ) ) {
				$profile['phone'] = sanitize_text_field( (string) $row['customer_phone'] );
			}
			if ( empty( $profile['alt_phone'] ) && ! empty( $row['customer_alt_phone'] ) ) {
				$profile['alt_phone'] = sanitize_text_field( (string) $row['customer_alt_phone'] );
			}
			foreach ( array( 'service' => 'service_address', 'billing' => 'billing_address' ) as $kind => $column ) {
				if ( isset( $addresses[ $kind ] ) || empty( $row[ $column ] ) ) {
					continue;
				}
				$a = json_decode( (string) $row[ $column ], true );
				if ( is_array( $a ) && ! empty( $a['address_line1'] ) ) {
					$addresses[ $kind ] = self::safe_address( $a );
				}
			}
		}
		return array( 'profile' => $profile, 'addresses' => $addresses );
	}

	/**
	 * Every active saved address the store holds for this customer, newest first, as raw rows.
	 * The caller must already have proved the email (signed in, or a booking code).
	 *
	 * @return array[]
	 */
	public static function store_addresses( string $email, int $limit = 20 ): array {
		global $wpdb;
		$email = strtolower( trim( sanitize_email( $email ) ) );
		if ( ! is_email( $email ) ) { return array(); }
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}fct_customers WHERE email = %s LIMIT 1", $email ) );
		if ( $id < 1 ) { return array(); }
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT type, address_1, address_2, city, state, postcode, country
			   FROM {$wpdb->prefix}fct_customer_addresses
			  WHERE customer_id = %d AND status = 'active' AND address_1 <> ''
			  ORDER BY id DESC LIMIT %d", $id, $limit
		), ARRAY_A );
	}

	/** The newest saved address; if it has no street, the street an earlier entry for the same building and PIN had. */
	private static function best( array $rows ): ?array {
		if ( ! $rows ) {
			return null;
		}
		$first = $rows[0];
		if ( '' !== trim( (string) $first['address_2'] ) ) {
			return $first;
		}
		foreach ( array_slice( $rows, 1 ) as $r ) {
			if ( '' !== trim( (string) $r['address_2'] )
				&& 0 === strcasecmp( trim( (string) $r['address_1'] ), trim( (string) $first['address_1'] ) )
				&& trim( (string) $r['postcode'] ) === trim( (string) $first['postcode'] ) ) {
				$first['address_2'] = $r['address_2'];
				break;
			}
		}
		return $first;
	}

	private static function safe_address( array $address ): array {
		$out = array();
		foreach ( array( 'address_line1', 'address_line2', 'city', 'state', 'postal_code', 'country' ) as $field ) {
			$out[ $field ] = sanitize_text_field( (string) ( $address[ $field ] ?? '' ) );
		}
		$out['country'] = strtoupper( $out['country'] );
		return $out;
	}
}
