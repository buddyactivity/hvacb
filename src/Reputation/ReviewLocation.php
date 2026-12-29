<?php
namespace HVACB\Reputation;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** One city for a customer-approved review, never a service coverage list or street address. */
final class ReviewLocation {
    public static function city( $raw ): string {
        if ( ! is_scalar( $raw ) ) { return '';
        }
        $city = ServiceContext::plain( (string) $raw );
        $city = preg_replace( '/[\r\n\t]+/u', ' ', $city );
        $city = trim( (string) $city );
        // Multiple-city coverage strings are not a location where a service happened.
        if ( ! $city || false !== strpbrk( $city, ',;|/' ) || preg_match( '/[<>]/', $city ) ) { return '';
        }
        return function_exists( 'mb_substr' ) ? mb_substr( $city, 0, 90 ) : substr( $city, 0, 90 );
    }

    public static function for_booking( ?array $booking = null ): array {
        $store = get_option( 'fluent_cart_store_settings', array() );
        $store_city = is_array( $store ) ? self::city( $store['store_city'] ?? '' ) : '';
        if ( null === $booking ) {
            return array( 'city' => $store_city, 'source' => $store_city ? 'store' : 'unknown' );
        }

        $kind = sanitize_key( (string) ( $booking['service_location'] ?? '' ) );
        if ( 'business' === $kind ) {
            return array( 'city' => $store_city, 'source' => $store_city ? 'store' : 'unknown' );
        }

        // Home/on-site appointments: the appointment service address, NOT a billing
        // address, owner's marketing coverage area, or customer's live location.
        $address = $booking['service_address'] ?? null;
        if ( is_string( $address ) ) { $address = json_decode( $address, true );
        }
        $city = is_array( $address ) ? self::city( $address['city'] ?? '' ) : '';
        return array( 'city' => $city, 'source' => $city ? 'booking' : 'unknown' );
    }
}
