<?php
namespace HVACB\Core;

use HVACB\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Business capability + terminology configuration.
 *
 * Capabilities are administrator-controlled (which features a business may use)
 * and default ON, except the few listed in OFF_BY_DEFAULT. Industry selection
 * drives customer-facing terminology and seed content only - it does not create
 * industry-specific data models.
 *
 * Everything that differs by industry is listed in IndustryProfile. Register a new
 * industry in industries() below, add its words in industry_terminology(), and give it
 * a line in each IndustryProfile table.
 *
 * Dependencies: invoices and mailerpress require crm (no Deal -> no Invoice/marketing).
 */
final class BusinessConfiguration {
    const OPTION  = 'hvacb_business_configuration';
    const VERSION = 4;

    /** Boolean feature flags exposed to the administrator (default true unless listed in OFF_BY_DEFAULT). */
    const FEATURES = array( 'appointments', 'payments', 'crm', 'invoices', 'products', 'mailerpress', 'loyalty', 'plans' );

    /** Features that stay off until the administrator switches them on (an unsaved flag is otherwise ON). */
    const OFF_BY_DEFAULT = array( 'plans' );

    public static function industries() {
        return array(
            'salon'          => 'Salon & Beauty',
            'automotive'     => 'Automotive — Bike / Car Service',
            'driving-school' => 'Driving School',
            'pet-services'   => 'Pet Services',
            'pet-clinic'     => 'Pet Clinic',
            'electrician'    => 'Electrical Services',
            'plumber'        => 'Plumbing',
            'hvac'           => 'HVAC',
            'lawyer'         => 'Legal Services',
            'photographer'   => 'Photography',
            'pest-control'   => 'Pest Control',
            'packers-movers' => 'Packers & Movers',
            'real-estate'    => 'Real Estate / Estate Agent',
            'hotel'          => 'Hotel / Accommodation',
            'restaurant'     => 'Restaurant',
            'cafe'           => 'Café',
            'retail'         => 'Retail',
            'generic'        => 'Other / General Business',
        );
    }

    public static function base_terminology() {
        return array( 'staff' => 'Staff', 'customer' => 'Customer', 'service' => 'Service', 'booking' => 'Booking' );
    }

    /** Industry-specific customer-facing labels (terminology only). */
    public static function industry_terminology( $type = '' ) {
        $type = sanitize_key( $type ?: BusinessContext::type() );
        $profiles = array(
            'salon'          => array( 'staff' => 'Professional', 'customer' => 'Client', 'booking' => 'Appointment' ),
            'automotive'     => array( 'staff' => 'Technician', 'booking' => 'Service Appointment' ),
            'driving-school' => array( 'staff' => 'Instructor', 'customer' => 'Student', 'service' => 'Lesson', 'booking' => 'Lesson' ),
            'pet-services'   => array( 'staff' => 'Professional', 'customer' => 'Pet Owner', 'booking' => 'Appointment' ),
            'pet-clinic'     => array( 'staff' => 'Veterinarian', 'customer' => 'Pet Owner', 'service' => 'Treatment', 'booking' => 'Appointment' ),
            'electrician'    => array( 'staff' => 'Electrician', 'booking' => 'Service Request' ),
            'plumber'        => array( 'staff' => 'Plumber', 'booking' => 'Service Request' ),
            'hvac'           => array( 'staff' => 'Technician', 'booking' => 'Service Request' ),
            'lawyer'         => array( 'staff' => 'Lawyer', 'customer' => 'Client', 'service' => 'Matter', 'booking' => 'Consultation' ),
            'photographer'   => array( 'staff' => 'Team Member', 'customer' => 'Client', 'service' => 'Package', 'booking' => 'Project' ),
            'pest-control'   => array( 'staff' => 'Technician', 'booking' => 'Service Appointment' ),
            'packers-movers' => array( 'staff' => 'Crew Member', 'service' => 'Move', 'booking' => 'Move' ),
            'real-estate'    => array( 'staff' => 'Agent', 'customer' => 'Lead', 'service' => 'Property Service', 'booking' => 'Enquiry' ),
            'hotel'          => array( 'staff' => 'Front Desk', 'customer' => 'Guest', 'service' => 'Room', 'booking' => 'Stay' ),
            'restaurant'     => array( 'staff' => 'Server', 'customer' => 'Guest', 'service' => 'Menu Item', 'booking' => 'Reservation' ),
            'cafe'           => array( 'staff' => 'Barista', 'service' => 'Item', 'booking' => 'Order' ),
            'retail'         => array( 'staff' => 'Sales Associate', 'service' => 'Product', 'booking' => 'Order' ),
        );
        return array_merge( self::base_terminology(), $profiles[ $type ] ?? array() );
    }



    public static function defaults() {
        $caps = array();
        foreach ( self::FEATURES as $feature ) { $caps[ $feature ] = ! in_array( $feature, self::OFF_BY_DEFAULT, true );
        }
        $caps['service_locations'] = IndustryProfile::service_locations( BusinessContext::type() );
        return array(
            'version'      => self::VERSION,
            'industry'     => BusinessContext::type(),
            'capabilities' => $caps,
            'terminology'  => self::industry_terminology(),
        );
    }

    public static function get() {
        $saved    = get_option( self::OPTION, array() );
        $saved    = is_array( $saved ) ? $saved : array();
        $industry = sanitize_key( $saved['industry'] ?? BusinessContext::type() );
        $saved_caps = isset( $saved['capabilities'] ) && is_array( $saved['capabilities'] ) ? $saved['capabilities'] : array();
        $saved_terms = isset( $saved['terminology'] ) && is_array( $saved['terminology'] ) ? $saved['terminology'] : array();

        $caps = array();
        foreach ( self::FEATURES as $feature ) { $caps[ $feature ] = array_key_exists( $feature, $saved_caps ) ? ! empty( $saved_caps[ $feature ] ) : ! in_array( $feature, self::OFF_BY_DEFAULT, true );
        }

        // Dependencies: no CRM => no invoices, no marketing.
        if ( empty( $caps['crm'] ) ) { $caps['invoices'] = false; $caps['mailerpress'] = false; }

        // Until the owner saves a choice, the industry decides where services are delivered.
        $locations = isset( $saved_caps['service_locations'] ) && is_array( $saved_caps['service_locations'] ) ? $saved_caps['service_locations'] : IndustryProfile::service_locations( $industry ?: BusinessContext::type() );
        $locations = array_values( array_intersect( array_map( 'sanitize_key', $locations ), array( 'business', 'customer' ) ) );
        if ( ! $locations ) { $locations = array( 'business' );
        }
        $caps['service_locations'] = $locations;

        return array(
            'version'      => self::VERSION,
            'industry'     => $industry ?: BusinessContext::type(),
            'capabilities' => $caps,
            'terminology'  => array_merge( self::industry_terminology( $industry ), $saved_terms ),
        );
    }

    public static function enabled( $capability ) {
        $capability = sanitize_key( $capability );
        return ! empty( self::get()['capabilities'][ $capability ] );
    }

    /** Appointments are offered only when the admin enables the feature AND the owner is accepting them. */
    public static function appointments_active() {
        if ( ! self::enabled( 'appointments' ) ) { return false;
        }
        $b = get_option( 'hvacb_booking', array() );
        return ! is_array( $b ) || ! isset( $b['appointments_enabled'] ) || ! empty( $b['appointments_enabled'] ); // on unless the owner turns it off
    }

    public static function service_locations() { return self::get()['capabilities']['service_locations']; }

    public static function label( $key, $fallback = '' ) {
        $key = sanitize_key( $key );
        // Canonical vocabulary now lives in the terminology registry.
        if ( '' !== TerminologyRegistry::type_of( $key ) ) { return TerminologyRegistry::singular( $key );
        }
        $config = self::get();
        return isset( $config['terminology'][ $key ] ) && '' !== trim( (string) $config['terminology'][ $key ] ) ? (string) $config['terminology'][ $key ] : $fallback;
    }

    public static function save( array $input ) {
        $industry  = sanitize_key( $input['industry'] ?? BusinessContext::type() );
        $caps_in   = isset( $input['capabilities'] ) && is_array( $input['capabilities'] ) ? $input['capabilities'] : array();
        $terms_in  = isset( $input['terminology'] ) && is_array( $input['terminology'] ) ? $input['terminology'] : array();

        $caps = array();
        foreach ( self::FEATURES as $feature ) { $caps[ $feature ] = ! empty( $caps_in[ $feature ] );
        }
        if ( empty( $caps['crm'] ) ) { $caps['invoices'] = false; $caps['mailerpress'] = false; }

        $locations = isset( $caps_in['service_locations'] ) && is_array( $caps_in['service_locations'] ) ? $caps_in['service_locations'] : array( 'business' );
        $locations = array_values( array_intersect( array_map( 'sanitize_key', $locations ), array( 'business', 'customer' ) ) );
        if ( ! $locations ) { $locations = array( 'business' );
        }
        $caps['service_locations'] = $locations;

        $defaults_terms = self::industry_terminology( $industry );
        $terms = array();
        foreach ( array_keys( $defaults_terms ) as $key ) {
            $value = isset( $terms_in[ $key ] ) ? sanitize_text_field( $terms_in[ $key ] ) : $defaults_terms[ $key ];
            $terms[ $key ] = '' !== $value ? $value : $defaults_terms[ $key ];
        }

        $config = array( 'version' => self::VERSION, 'industry' => $industry, 'capabilities' => $caps, 'terminology' => $terms );
        $result = update_option( self::OPTION, $config, false ) ? $config : self::get();
        // Batch B (2.1) wired: industry/capabilities changes affect resolved
        // terminology (TerminologyRegistry::resolved() reads BusinessConfiguration::get()),
        // so the cached resolution must be invalidated here too, not only in
        // TerminologyRegistry's own save methods.
        Cache::invalidate_group( TerminologyRegistry::CACHE_GROUP );

        return $result;
    }
}
