<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Country map: everything that depends on WHERE the business is.
 *
 * The owner chooses a country once (Settings > Business Information). That
 * choice decides the phone format, the address labels, the customer-facing
 * currency default, the payment methods offered, the calendar of campaigns
 * and the climate used for seasonal themes. Industry decides the wording and
 * how often customers return (IndustryProfile). The two are independent: the
 * same code and data model run for every country and industry.
 *
 * Adding a country = one entry in data() below. Plan & Features > How it
 * works > Industry setup lists the countries and anything still missing.
 */
final class RegionProfile {
    const OPTION   = 'hvacb_business_country';
    const FALLBACK = 'IN';

    private static $memo = null;

    /** Values that apply when a country does not say otherwise. */
    private static function base(): array {
        return array(
            'name' => '', 'currency' => 'USD', 'dial' => '', 'trunk' => '', 'national_len' => 10, 'mobile' => '',
            'postal_label' => 'Postal code', 'postal_example' => '', 'state_label' => 'State / region',
            'address_hint' => 'Street, area, city, postal code',
            'payments' => array( 'cash' ), 'calendar' => array( 'calendar' ), 'climate' => 'temperate',
            'hemisphere' => 'north', 'locale' => 'en', 'whatsapp' => false,
            'festivals' => array(), 'calendar_skip' => array( 'calendar_thanksgiving' ), 'money_scale' => 1.0, 'consent' => 'standard',
        );
    }

    public static function data(): array {
        if ( null !== self::$memo ) { return self::$memo;
        }
        $d = array(
            'IN' => array( 'name' => 'India', 'currency' => 'INR', 'dial' => '91', 'trunk' => '0', 'national_len' => 10, 'mobile' => '/^[6-9]\d{9}$/',
                'postal_label' => 'PIN code', 'postal_example' => '400001', 'state_label' => 'State', 'address_hint' => 'House / flat, street, area, city, PIN',
                'payments' => array( 'cash', 'upi' ), 'calendar' => array( 'festival', 'calendar' ), 'festivals' => 'all', 'climate' => 'monsoon', 'hemisphere' => 'north', 'locale' => 'en-IN', 'whatsapp' => true, 'money_scale' => 1.0, 'consent' => 'in' ),
            'US' => array( 'name' => 'United States', 'currency' => 'USD', 'dial' => '1', 'trunk' => '', 'national_len' => 10, 'mobile' => '/^[2-9]\d{2}[2-9]\d{6}$/',
                'postal_label' => 'ZIP code', 'postal_example' => '90210', 'state_label' => 'State', 'address_hint' => 'Street, apt / unit, city, ZIP',
                'payments' => array( 'cash' ), 'calendar' => array( 'calendar' ), 'calendar_skip' => array(), 'climate' => 'temperate', 'hemisphere' => 'north', 'money_scale' => 0.02, 'locale' => 'en-US', 'consent' => 'can_spam' ),
            'CA' => array( 'name' => 'Canada', 'currency' => 'CAD', 'dial' => '1', 'trunk' => '', 'national_len' => 10, 'mobile' => '/^[2-9]\d{2}[2-9]\d{6}$/',
                'postal_label' => 'Postal code', 'postal_example' => 'M5V 2T6', 'state_label' => 'Province', 'address_hint' => 'Street, unit, city, postal code',
                'payments' => array( 'cash' ), 'calendar' => array( 'calendar' ), 'calendar_skip' => array(), 'climate' => 'temperate', 'hemisphere' => 'north', 'money_scale' => 0.03, 'locale' => 'en-CA', 'consent' => 'casl' ),
            'GB' => array( 'name' => 'United Kingdom', 'currency' => 'GBP', 'dial' => '44', 'trunk' => '0', 'national_len' => 10, 'mobile' => '/^7\d{9}$/',
                'postal_label' => 'Postcode', 'postal_example' => 'SW1A 1AA', 'state_label' => 'County', 'address_hint' => 'House number and street, town, postcode',
                'payments' => array( 'cash' ), 'calendar' => array( 'calendar' ), 'climate' => 'temperate', 'hemisphere' => 'north', 'money_scale' => 0.02, 'locale' => 'en-GB', 'consent' => 'gdpr' ),
            'AU' => array( 'name' => 'Australia', 'currency' => 'AUD', 'dial' => '61', 'trunk' => '0', 'national_len' => 9, 'mobile' => '/^4\d{8}$/',
                'postal_label' => 'Postcode', 'postal_example' => '2000', 'state_label' => 'State / territory', 'address_hint' => 'Street, suburb, state, postcode',
                'payments' => array( 'cash' ), 'calendar' => array( 'calendar' ), 'climate' => 'temperate', 'hemisphere' => 'south', 'money_scale' => 0.03, 'locale' => 'en-AU', 'consent' => 'standard' ),
            'NZ' => array( 'name' => 'New Zealand', 'currency' => 'NZD', 'dial' => '64', 'trunk' => '0', 'national_len' => 9, 'mobile' => '/^2\d{7,9}$/',
                'postal_label' => 'Postcode', 'postal_example' => '1010', 'state_label' => 'Region', 'address_hint' => 'Street, suburb, city, postcode',
                'payments' => array( 'cash' ), 'calendar' => array( 'calendar' ), 'climate' => 'temperate', 'hemisphere' => 'south', 'money_scale' => 0.03, 'locale' => 'en-NZ', 'consent' => 'standard' ),
            'AE' => array( 'name' => 'United Arab Emirates', 'currency' => 'AED', 'dial' => '971', 'trunk' => '0', 'national_len' => 9, 'mobile' => '/^5\d{8}$/',
                'postal_label' => 'PO box', 'postal_example' => '', 'state_label' => 'Emirate', 'address_hint' => 'Building, street, area, emirate',
                'payments' => array( 'cash' ), 'calendar' => array( 'calendar', 'festival' ), 'festivals' => array( 'festival_eid' ), 'climate' => 'arid', 'hemisphere' => 'north', 'money_scale' => 0.1, 'locale' => 'en-AE', 'consent' => 'standard', 'whatsapp' => true ),
            'SG' => array( 'name' => 'Singapore', 'currency' => 'SGD', 'dial' => '65', 'trunk' => '', 'national_len' => 8, 'mobile' => '/^[89]\d{7}$/',
                'postal_label' => 'Postal code', 'postal_example' => '018956', 'state_label' => 'District', 'address_hint' => 'Block, street, unit, postal code',
                'payments' => array( 'cash' ), 'calendar' => array( 'calendar', 'festival' ), 'festivals' => array( 'festival_diwali', 'festival_eid' ), 'climate' => 'tropical', 'hemisphere' => 'north', 'money_scale' => 0.03, 'locale' => 'en-SG', 'consent' => 'standard' ),
            'ZA' => array( 'name' => 'South Africa', 'currency' => 'ZAR', 'dial' => '27', 'trunk' => '0', 'national_len' => 9, 'mobile' => '/^[6-8]\d{8}$/',
                'postal_label' => 'Postal code', 'postal_example' => '2000', 'state_label' => 'Province', 'address_hint' => 'Street, suburb, city, postal code',
                'payments' => array( 'cash' ), 'calendar' => array( 'calendar' ), 'climate' => 'temperate', 'hemisphere' => 'south', 'money_scale' => 0.3, 'locale' => 'en-ZA', 'consent' => 'standard' ),
        );
        $d = apply_filters( 'hvacb_region_profile_data', $d );
        self::$memo = is_array( $d ) ? $d : array();
        return self::$memo;
    }


    public static function is_known( $code ): bool {
        return isset( self::data()[ strtoupper( (string) $code ) ] );
    }

    /** The business's country: the owner's choice, else the stored business row, else India (the previous behaviour). */
    public static function country(): string {
        $code = strtoupper( (string) get_option( self::OPTION, '' ) );
        if ( '' === $code || ! self::is_known( $code ) ) {
            $code = '';
            try {
                $code = strtoupper( (string) BusinessContext::get()->getCountry() );
            } catch ( \Throwable $e ) {
                $code = '';
            }
        }
        return self::is_known( $code ) ? $code : self::FALLBACK;
    }


    /** The full pack for a country (default: the business's), with gaps filled from base(). */
    public static function get( $code = '' ): array {
        $code = strtoupper( (string) $code );
        if ( '' === $code || ! self::is_known( $code ) ) { $code = self::country();
        }
        $pack = self::data()[ $code ] ?? array();
        return array_merge( self::base(), $pack, array( 'code' => $code ) );
    }

    public static function dial( $code = '' ): string { return (string) self::get( $code )['dial']; }
    public static function currency( $code = '' ): string { return (string) self::get( $code )['currency']; }
    public static function postal_label( $code = '' ): string { return (string) self::get( $code )['postal_label']; }
    public static function state_label( $code = '' ): string { return (string) self::get( $code )['state_label']; }



    /** Season names by climate, in the order a year runs. */
    public static function climates(): array {
        $c = array(
            'monsoon'   => array( 'Summer', 'Monsoon', 'Winter', 'Festive' ),
            'temperate' => array( 'Spring', 'Summer', 'Autumn', 'Winter' ),
            'arid'      => array( 'Peak Summer', 'Autumn', 'Winter', 'Spring' ),
            'tropical'  => array( 'Dry Season', 'Rainy Season', 'Festive Season', 'Year-End' ),
        );
        $c = apply_filters( 'hvacb_region_climates', $c );
        return is_array( $c ) ? $c : array();
    }



    /**
     * How much a typical small amount in this country is worth compared with the
     * same amount in India (1.0). Used only to choose starting values for
     * money-valued defaults (reward values, thresholds, sample amounts). It is
     * a purchasing-power guide, not an exchange rate, and owner-saved values
     * are never changed by it.
     */
    public static function money_scale( $code = '' ): float {
        $scale = (float) self::get( $code )['money_scale'];
        return $scale > 0 ? $scale : 1.0;
    }

    /**
     * An amount written for India (rupees), expressed for this country as a
     * tidy number (1, 2, 5 or 10 times a power of ten). India returns the
     * amount unchanged. Never below $floor, except that 0 stays 0.
     */
    public static function scale_money( $inr, $floor = 1, $code = '' ): float {
        $inr = (float) $inr;
        $scale = self::money_scale( $code );
        if ( 1.0 === $scale || $inr <= 0 ) { return $inr;
        }
        $v = $inr * $scale;
        $mag = pow( 10, floor( log10( $v ) ) );
        $n = $v / $mag;
        $best = 1; $best_d = INF;
        foreach ( array( 1, 2, 5, 10 ) as $c ) {
            $d = abs( log( $n / $c ) );
            if ( $d < $best_d ) { $best_d = $d; $best = $c; }
        }
        return max( (float) $floor, round( $best * $mag, 6 ) );
    }

    /** Consent styles a country entry may use. */
    public static function consent_styles(): array {
        return array( 'standard', 'in', 'gdpr', 'can_spam', 'casl' );
    }

    /**
     * One short sentence shown with the offer-and-updates consent, beyond the
     * base wording. Empty for India and for "standard" so their text is
     * unchanged. A plain-language aid, not legal advice: the owner remains
     * responsible for meeting local marketing rules.
     */
    public static function consent_note( $code = '' ): string {
        switch ( (string) self::get( $code )['consent'] ) {
            case 'gdpr':
                $note = 'We will only use your email address to send you offers and updates about our services. You can withdraw your consent at any time using the unsubscribe link in every email, or this page.';
                break;
            case 'can_spam':
                $note = 'You can unsubscribe at any time using the link in every marketing email.';
                break;
            case 'casl':
                $note = 'You can withdraw your consent at any time using the unsubscribe link in every message.';
                break;
            default:
                $note = '';
        }
        $note = apply_filters( 'hvacb_consent_note', $note, (string) self::get( $code )['code'] );
        return is_string( $note ) ? $note : '';
    }


    /** What every country entry must provide. */
    public static function sections(): array {
        $filled = function ( $pack, $key ) { return isset( $pack[ $key ] ) && '' !== $pack[ $key ] && array() !== $pack[ $key ]; };
        return array(
            'name'         => array( 'label' => 'Country name', 'need' => 'required', 'where' => 'RegionProfile::data() > name', 'add' => 'The name shown in the country picker.', 'check' => function ( $p ) use ( $filled ) { return $filled( $p, 'name' ); } ),
            'currency'     => array( 'label' => 'Default currency', 'need' => 'required', 'where' => 'RegionProfile::data() > currency', 'add' => 'ISO code such as USD. The store currency still wins when it is set.', 'check' => function ( $p ) { return isset( $p['currency'] ) && 1 === preg_match( '/^[A-Z]{3}$/', (string) $p['currency'] ); } ),
            'phone'        => array( 'label' => 'Phone format', 'need' => 'required', 'where' => 'RegionProfile::data() > dial, trunk, national_len, mobile', 'add' => 'Country dialling code, the leading digit dropped from local numbers (trunk), the national number length and a pattern for a mobile number.', 'check' => function ( $p ) { return ! empty( $p['dial'] ) && ctype_digit( (string) $p['dial'] ) && ! empty( $p['national_len'] ) && ! empty( $p['mobile'] ) && false !== @preg_match( (string) $p['mobile'], '' ); } ),
            'address'      => array( 'label' => 'Address labels', 'need' => 'required', 'where' => 'RegionProfile::data() > postal_label, state_label', 'add' => 'What the country calls its postal code and its state or region (ZIP code / State, Postcode / County).', 'check' => function ( $p ) use ( $filled ) { return $filled( $p, 'postal_label' ) && $filled( $p, 'state_label' ); } ),
            'payments'     => array( 'label' => 'Payment methods', 'need' => 'required', 'where' => 'RegionProfile::data() > payments', 'add' => 'Methods offered at booking: cash, and upi where it exists.', 'check' => function ( $p ) use ( $filled ) { return $filled( $p, 'payments' ); } ),
            'calendar'     => array( 'label' => 'Campaign calendar', 'need' => 'recommended', 'where' => 'RegionProfile::data() > calendar', 'add' => 'Which groups of occasion campaigns apply: calendar (New Year, Mother\'s Day and so on) and festival. Use festivals (a list of festival_* keys, or all) to say which festivals, and calendar_skip for calendar days that do not apply.', 'check' => function ( $p ) use ( $filled ) { return $filled( $p, 'calendar' ); } ),
            'climate'      => array( 'label' => 'Climate and hemisphere', 'need' => 'recommended', 'where' => 'RegionProfile::data() > climate, hemisphere', 'add' => 'Decides which seasons a business plans around (monsoon, temperate, arid, tropical; north or south).', 'check' => function ( $p ) use ( $filled ) { return $filled( $p, 'climate' ) && isset( self::climates()[ $p['climate'] ] ) && in_array( $p['hemisphere'] ?? '', array( 'north', 'south' ), true ); } ),
            'money'        => array( 'label' => 'Money scale', 'need' => 'recommended', 'where' => 'RegionProfile::data() > money_scale', 'add' => 'How a typical small amount compares with India (1.0). For example 0.02 means 100 rupees is about 2 in this currency. Used for starting reward values and thresholds.', 'check' => function ( $p ) { return isset( $p['money_scale'] ) && is_numeric( $p['money_scale'] ) && (float) $p['money_scale'] > 0; } ),
            'consent'      => array( 'label' => 'Consent wording', 'need' => 'recommended', 'where' => 'RegionProfile::data() > consent', 'add' => 'standard, in, gdpr, can_spam or casl: which short sentence is shown with the offers-and-updates consent. Not legal advice; the owner remains responsible for local marketing rules.', 'check' => function ( $p ) { return isset( $p['consent'] ) && in_array( $p['consent'], RegionProfile::consent_styles(), true ); } ),
            'locale'       => array( 'label' => 'Number and date format', 'need' => 'recommended', 'where' => 'RegionProfile::data() > locale', 'add' => 'Locale such as en-GB, used for amounts and dates.', 'check' => function ( $p ) { return isset( $p['locale'] ) && 1 === preg_match( '/^[a-z]{2}(-[A-Z]{2})?$/', (string) $p['locale'] ); } ),
        );
    }


    /** code => array( name, state ready|usable|incomplete, todo => [ [label, need, where, add] ] ). */
    public static function audit(): array {
        $out = array();
        foreach ( self::data() as $code => $pack ) {
            $raw = (array) $pack; // check what the entry itself says, not the general fallbacks
            $todo = array();
            foreach ( self::sections() as $key => $section ) {
                $ok = false;
                try { $ok = (bool) call_user_func( $section['check'], $raw ); } catch ( \Throwable $e ) { $ok = false; }
                if ( ! $ok ) { $todo[] = array( 'key' => $key, 'label' => $section['label'], 'need' => $section['need'], 'where' => $section['where'], 'add' => $section['add'] );
                }
            }
            $state = 'ready';
            foreach ( $todo as $t ) { if ( 'required' === $t['need'] ) { $state = 'incomplete'; break; } $state = 'usable'; }
            $out[ $code ] = array( 'label' => (string) ( $raw['name'] ?? $code ) ?: $code, 'state' => $state, 'todo' => $todo );
        }
        return $out;
    }
}
