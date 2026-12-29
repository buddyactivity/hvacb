<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical read API for the active HVACB business.
 *
 * Core modules and companion plugins should use this class instead of
 * reading hvacb_settings or wp_hvacb_businesses directly. This keeps the
 * business identity source stable while the settings UI evolves.
 */
final class BusinessContext {
    const OPTION_TYPE = 'hvacb_business_type';
    const OPTION_ID   = 'hvacb_business_id';

    private static $cache = null;

    public static function type() {
        $type = sanitize_key( (string) get_option( self::OPTION_TYPE, 'generic' ) );
        return $type ?: 'generic';
    }

    /**
     * The active business id, for both scoping reads and stamping new rows.
     *
     * Every business_id column in Schema.php either defaults to 1 or is written
     * as 1, and SlotLock, Growth, Loyalty and 27 other call sites all resolve a
     * missing option to 1. This method agrees with them. Returning 0 here instead
     * made reads disagree with writes: AudienceEngine filters
     * `b.business_id = %d` with this value against booking rows holding 1, so on
     * an install whose option is missing the segmentation query matched nothing.
     *
     * Use configured() -- not a zero from this method -- to ask whether a business
     * has actually been set up.
     */
    public static function business_id() {
        $id = absint( get_option( self::OPTION_ID, 0 ) );
        return $id > 0 ? $id : 1;
    }

    /** Whether a business row has actually been chosen (business_id() always answers with one). */
    public static function configured() {
        return absint( get_option( self::OPTION_ID, 0 ) ) > 0;
    }

    public static function is( $type ) {
        return self::type() === sanitize_key( $type );
    }

    public static function set_type( $type ) {
        $type = sanitize_key( $type );
        if ( '' === $type ) { return false;
        }
        self::$cache = null;
        return update_option( self::OPTION_TYPE, $type, false );
    }

    public static function set_business_id( $business_id ) {
        self::$cache = null;
        return update_option( self::OPTION_ID, absint( $business_id ), false );
    }

    /**
     * The currency set in the FluentCart store settings, as three capital letters;
     * '' when the store has none. This is the only source: no currency is assumed.
     */
    public static function store_currency() {
        $store = get_option( 'fluent_cart_store_settings' );
        if ( is_array( $store ) && ! empty( $store['currency'] ) && preg_match( '/^[A-Za-z]{3}$/', (string) $store['currency'] ) ) {
            return strtoupper( (string) $store['currency'] );
        }
        return '';
    }

    public static function get() {
        if ( null !== self::$cache ) { return self::$cache;
        }

        global $wpdb;
        // Unchanged behaviour: with no business chosen this still reports id 0.
        if ( ! self::configured() ) { return self::$cache = new BusinessData( array( 'id' => 0, 'business_type' => self::type() ) );
        }
        $id = self::business_id();

        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hvacb_businesses WHERE id = %d LIMIT 1",
            $id
        ), ARRAY_A );

        self::$cache = new BusinessData( is_array( $row ) ? $row : array( 'id' => $id, 'business_type' => self::type() ) );
        return self::$cache;
    }
}

final class BusinessData {
    private $data;

    public function __construct( array $data ) { $this->data = $data; }

    public function id() { return absint( $this->data['id'] ?? 0 ); }
    public function type() { return sanitize_key( (string) ( $this->data['business_type'] ?? BusinessContext::type() ) ); }
    public function getName() { return (string) ( $this->data['name'] ?? '' ); }
    public function getEmail() { return (string) ( $this->data['email'] ?? '' ); }
    public function getPhone() { return (string) ( $this->data['phone'] ?? '' ); }
    public function getWebsite() { return (string) ( $this->data['website'] ?? '' ); }
    public function getGoogleBusinessProfileUrl() { return (string) ( $this->data['google_business_profile_url'] ?? '' ); }
    public function getArea() { return (string) ( $this->data['address_area'] ?? '' ); }
    public function getAddress() { return (string) ( $this->data['address_line1'] ?? '' ); }
    public function getAddressLine2() { return (string) ( $this->data['address_line2'] ?? '' ); }
    public function getCity() { return (string) ( $this->data['city'] ?? '' ); }
    public function getState() { return (string) ( $this->data['state'] ?? '' ); }
    public function getPostalCode() { return (string) ( $this->data['postal_code'] ?? '' ); }
    public function getCountry() { return (string) ( $this->data['country'] ?? 'IN' ); }
    public function getTimezone() { return (string) ( $this->data['timezone'] ?? 'UTC' ); }

    /**
     * The FluentCart store currency is the single source of truth (it is the
     * checkout engine and the amounts must match what Bit CRM receives). Nothing
     * else is used and no currency is assumed: '' when the store has none.
     */
    public function getCurrency() {
        return BusinessContext::store_currency();
    }

}
