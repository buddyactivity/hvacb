<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: cleaning the Business profile form. Returns clean values plus plain-language problems. */
final class BusinessProfileRules {
	const TEXT_FIELDS = array(
		'name' => 191, 'phone' => 50, 'address_line1' => 191, 'address_line2' => 191,
		'address_area' => 191, 'city' => 100, 'state' => 100, 'postal_code' => 30,
	);

	/** @return array{values:array,errors:array} */
	public static function clean( array $in, array $industries ): array {
		$v = array();
		$e = array();

		$type = strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) ( $in['business_type'] ?? '' ) ) );
		if ( ! isset( $industries[ $type ] ) ) {
			$e[]  = 'Choose the type of business.';
			$type = '';
		}
		$v['business_type'] = $type;
		$v['service_locations'] = self::locations( $in['service_locations'] ?? array() );

		foreach ( self::TEXT_FIELDS as $k => $max ) {
			$s      = trim( preg_replace( '/\s+/', ' ', strip_tags( (string) ( $in[ $k ] ?? '' ) ) ) );
			$v[ $k ] = function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
		}
		if ( '' === $v['name'] ) {
			$e[] = 'Enter your business name.';
		}

		$email = trim( (string) ( $in['email'] ?? '' ) );
		if ( '' !== $email && ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			$e[]   = 'That email address does not look right.';
			$email = '';
		}
		$v['email'] = $email;

		foreach ( array( 'website' => 'website address', 'google_business_profile_url' => 'Google review link' ) as $k => $label ) {
			$u = trim( (string) ( $in[ $k ] ?? '' ) );
			if ( '' !== $u && ! preg_match( '#^https?://#i', $u ) ) {
				$u = 'https://' . $u;
			}
			if ( '' !== $u && ( ! filter_var( $u, FILTER_VALIDATE_URL ) || strlen( $u ) > 500 ) ) {
				$e[] = 'The ' . $label . ' does not look right.';
				$u   = '';
			}
			if ( 'google_business_profile_url' === $k && '' !== $u && ! \HVACB\Reputation\Settings::valid_google_url( $u ) ) {
				$e[] = 'Use the secure Google review link from Google Business Profile.';
				$u = '';
			}
			$v[ $k ] = $u;
		}

		$c = strtoupper( trim( (string) ( $in['country'] ?? '' ) ) );
		$v['country'] = preg_match( '/^[A-Z]{2}$/', $c ) ? $c : 'IN';
		return array( 'values' => $v, 'errors' => $e );
	}

	/** Where the work happens: any of business / customer, never empty (falls back to the business). */
	public static function locations( $posted ): array {
		$posted = is_array( $posted ) ? $posted : array( $posted );
		$out    = array();
		foreach ( array( 'business', 'customer' ) as $k ) {
			if ( in_array( $k, $posted, true ) ) {
				$out[] = $k;
			}
		}
		return $out ? $out : array( 'business' );
	}
}
