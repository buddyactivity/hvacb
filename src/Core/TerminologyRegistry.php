<?php
namespace HVACB\Core;

use HVACB\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical, extensible vocabulary for the whole platform: the words customers see,
 * and the tags/segmentation values pushed to Bit CRM + MailerPress.
 */
final class TerminologyRegistry {
    const OPTION = 'hvacb_terminology';
    const CACHE_GROUP = 'hvacb_config';

    private static function place_defaults() {
        return array(
            'salon' => 'Salon', 'automotive' => 'Garage', 'driving-school' => 'School',
            'pet-services' => 'Studio', 'photographer' => 'Studio', 'lawyer' => 'Office',
            'electrician' => 'Office', 'plumber' => 'Office', 'hvac' => 'Office',
            'pest-control' => 'Office', 'real-estate' => 'Office', 'generic' => 'Business',
        );
    }

    /**
     * Pre-filled words that differ by industry beyond the four core nouns
     * (BusinessConfiguration::industry_terminology) and the place word. Every
     * industry starts from the same base and overrides only what reads wrongly
     * for it; the owner can still change any of them under Terminology.
     *
     *   book     : the action verb ("Book", "Request", "Enquire")
     *   advance  : money taken up front ("Advance", "Retainer", "Booking Fee")
     *   walk_in  : the word for a booking made directly rather than online; it
     *              names the source tag and the matching customer group
     */
    public static function industry_extras( $industry = '' ) {
        $industry = sanitize_key( $industry ?: BusinessContext::type() );
        $base = array( 'book' => 'Book', 'advance' => 'Advance', 'walk_in' => 'Walk-in' );
        $overrides = array(
            'electrician'  => array( 'book' => 'Request', 'walk_in' => 'Direct' ),
            'plumber'      => array( 'book' => 'Request', 'walk_in' => 'Direct' ),
            'hvac'         => array( 'book' => 'Request', 'walk_in' => 'Direct' ),
            'pest-control' => array( 'walk_in' => 'Direct' ),
            'lawyer'       => array( 'advance' => 'Retainer' ),
            'photographer' => array( 'advance' => 'Booking Fee' ),
            'real-estate'  => array( 'book' => 'Enquire', 'advance' => 'Token Amount' ),
        );
        return array_merge( $base, $overrides[ $industry ] ?? array() );
    }

    /**
     * Service Plans & Packages words. The platform calls the feature "Plan" and one
     * spendable unit a "Visit"; each industry starts from words that read naturally
     * for it (salon: Package / Session, driving school: Lesson Pack / Lesson, pest
     * control: Protection Plan / Treatment). Terminology only: no industry branches
     * anywhere else. The owner can change both words under Terminology.
     *
     *   plan      : what the customer holds ("Plan", "Package", "Lesson Pack")
     *   plan_unit : one spendable unit ("Visit", "Session", "Lesson")
     */
    public static function plan_words( $industry = '' ) {
        $industry = sanitize_key( $industry ?: BusinessContext::type() );
        $base = array( 'plan' => 'Plan', 'plan_unit' => 'Visit' );
        $overrides = array(
            'salon'          => array( 'plan' => 'Package', 'plan_unit' => 'Session' ),
            'automotive'     => array( 'plan' => 'Service Plan' ),
            'driving-school' => array( 'plan' => 'Lesson Pack', 'plan_unit' => 'Lesson' ),
            'pet-services'   => array( 'plan' => 'Package' ),
            'electrician'    => array( 'plan' => 'Service Plan' ),
            'plumber'        => array( 'plan' => 'Service Plan' ),
            'hvac'           => array( 'plan' => 'Service Plan' ),
            'lawyer'         => array( 'plan' => 'Consultation Pack', 'plan_unit' => 'Consultation' ),
            'photographer'   => array( 'plan' => 'Package', 'plan_unit' => 'Session' ),
            'pest-control'   => array( 'plan' => 'Protection Plan', 'plan_unit' => 'Treatment' ),
            'real-estate'    => array( 'plan_unit' => 'Service' ),
            'restaurant'     => array( 'plan' => 'Dining Pass', 'plan_unit' => 'Meal' ),
            'cafe'           => array( 'plan' => 'Coffee Pass', 'plan_unit' => 'Drink' ),
            'retail'         => array( 'plan' => 'Voucher Pack', 'plan_unit' => 'Order' ),
            'hotel'          => array( 'plan' => 'Stay Pack', 'plan_unit' => 'Night' ),
            'packers-movers' => array( 'plan' => 'Move Plan', 'plan_unit' => 'Move' ),
            'pet-clinic'     => array( 'plan' => 'Care Plan' ),
        );
        return array_merge( $base, $overrides[ $industry ] ?? array() );
    }

    /** The words above the specials on the home page, by industry. The owner can change them under Wording. */
    public static function specials_words( $industry = '' ) {
        $industry = sanitize_key( $industry ?: BusinessContext::type() );
        $all = array(
            'hvac'           => array( 'Limited-Time Offers', 'Seasonal Specials', 'Seasonal savings on tune-ups and repairs.' ),
            'salon'          => array( 'Treat Yourself', "Today's Specials", 'Special prices on salon services.' ),
            'automotive'     => array( 'Service Deals', 'Seasonal Service Specials', 'Savings on maintenance and repairs.' ),
            'driving-school' => array( 'Start Driving', 'Lesson Offers', 'Savings on lessons and lesson packs.' ),
            'pet-services'   => array( 'Pamper Your Pet', 'Pet Care Specials', 'Special prices on grooming and pet care.' ),
            'pet-clinic'     => array( 'Healthy Pets', 'Wellness Offers', 'Savings on check-ups and preventive care.' ),
            'electrician'    => array( 'Limited-Time Offers', 'Electrical Specials', 'Savings on safety checks and electrical work.' ),
            'plumber'        => array( 'Limited-Time Offers', 'Plumbing Specials', 'Savings on drain, leak and water heater services.' ),
            'pest-control'   => array( 'Limited-Time Offers', 'Seasonal Pest Specials', 'Savings on inspections and treatments.' ),
            'lawyer'         => array( 'Getting Started', 'Consultation Offers', 'Clear fees for first consultations.' ),
            'photographer'   => array( 'Now Booking', 'Session Offers', 'Special prices on photo sessions.' ),
            'real-estate'    => array( 'Current Offers', 'Featured Offers', 'Special offers on our property services.' ),
            'hotel'          => array( 'Stay and Save', 'Special Offers', 'Better value on rooms and extras.' ),
            'restaurant'     => array( 'From Our Kitchen', "Today's Specials", 'Dishes at special prices.' ),
            'cafe'           => array( 'Fresh Today', "Today's Specials", 'Drinks and bites at special prices.' ),
            'retail'         => array( 'Limited-Time Offers', "Today's Deals", 'Special prices on selected products.' ),
            'packers-movers' => array( 'Plan Your Move', 'Moving Offers', 'Savings on packing and moving services.' ),
        );
        $row = $all[ $industry ] ?? array( 'Limited-Time Offers', 'Special Offers', 'Special prices on selected services.' );
        return array( 'specials_label' => $row[0], 'specials_heading' => $row[1], 'specials_line' => $row[2] );
    }

    /** One specials text: the owner's wording, else (heading only) a section name the owner typed, else the industry's. */
    public static function specials_text( $key, $section_name = '' ) {
        $saved = get_option( self::OPTION, array() );
        $own = is_array( $saved ) ? trim( (string) ( $saved[ $key ]['value'] ?? '' ) ) : '';
        if ( '' !== $own ) { return $own;
        }
        $name = trim( (string) $section_name );
        // "Today's Special" is the old built-in section name, not something the owner typed.
        if ( 'specials_heading' === $key && '' !== $name && "Today's Special" !== $name ) { return $name;
        }
        $words = self::specials_words();
        return $words[ $key ] ?? '';
    }

    private static function plural_map() {
        return array(
            'Staff' => 'Staff', 'Customer' => 'Customers', 'Service' => 'Services', 'Booking' => 'Bookings',
            'Category' => 'Categories', 'Professional' => 'Professionals', 'Client' => 'Clients',
            'Appointment' => 'Appointments', 'Technician' => 'Technicians', 'Instructor' => 'Instructors',
            'Student' => 'Students', 'Lesson' => 'Lessons', 'Electrician' => 'Electricians',
            'Plumber' => 'Plumbers', 'Lawyer' => 'Lawyers', 'Matter' => 'Matters',
            'Consultation' => 'Consultations', 'Team Member' => 'Team Members', 'Package' => 'Packages',
            'Project' => 'Projects', 'Agent' => 'Agents', 'Lead' => 'Leads', 'Pet Owner' => 'Pet Owners',
            'Service Appointment' => 'Service Appointments', 'Service Request' => 'Service Requests',
            'Property Service' => 'Property Services', 'Enquiry' => 'Enquiries',
            'Salon' => 'Salons', 'Garage' => 'Garages', 'School' => 'Schools', 'Studio' => 'Studios',
            'Office' => 'Offices', 'Business' => 'Businesses', 'Clinic' => 'Clinics', 'Store' => 'Stores',
            'Point' => 'Points', 'Reward' => 'Rewards',
            'Advance' => 'Advances', 'Retainer' => 'Retainers', 'Booking Fee' => 'Booking Fees', 'Token Amount' => 'Token Amounts',
            'Plan' => 'Plans', 'Service Plan' => 'Service Plans', 'Lesson Pack' => 'Lesson Packs',
            'Consultation Pack' => 'Consultation Packs', 'Protection Plan' => 'Protection Plans',
            'Visit' => 'Visits', 'Session' => 'Sessions', 'Treatment' => 'Treatments',
            'Meal' => 'Meals', 'Drink' => 'Drinks', 'Order' => 'Orders', 'Night' => 'Nights', 'Move' => 'Moves',
        );
    }

    private static function pluralize( $word ) {
        $word = (string) $word;
        $map = self::plural_map();
        if ( isset( $map[ $word ] ) ) { return $map[ $word ];
        }
        if ( '' === $word ) { return $word;
        }
        $lower = strtolower( $word );
        if ( preg_match( '/(s|x|z|ch|sh)$/', $lower ) ) { return $word . 'es';
        }
        if ( preg_match( '/[^aeiou]y$/', $lower ) ) { return substr( $word, 0, -1 ) . 'ies';
        }
        return $word . 's';
    }

    public static function definition() {
        $def = array(
            'people' => array(
                'label' => 'People', 'tab' => 'booking',
                'intro' => 'Who books, and who does the work.',
                'terms' => array(
                    'staff' => array( 'type' => 'noun', 'label' => 'Staff', 'where_used' => 'Staff picker, booking form, CRM contact owner, greetings' ),
                    'customer' => array( 'type' => 'noun', 'label' => 'Customer', 'where_used' => 'Booking form, CRM contact, marketing' ),
                ),
            ),
            'offerings' => array(
                'label' => 'Offerings', 'tab' => 'catalog',
                'intro' => 'What the business sells and how it is grouped.',
                'terms' => array(
                    'service' => array( 'type' => 'noun', 'label' => 'Service', 'where_used' => 'Catalogue, cart, invoice lines' ),
                    'category' => array( 'type' => 'noun', 'label' => 'Category', 'where_used' => 'Catalogue section headings' ),
                ),
            ),
            'home_page' => array(
                'label' => 'Home page', 'tab' => 'catalog',
                'intro' => 'The words above the specials on your home page.',
                'terms' => array(
                    'specials_label' => array( 'type' => 'verb', 'label' => 'Specials: small label', 'where_used' => 'Home page, above the specials heading' ),
                    'specials_heading' => array( 'type' => 'verb', 'label' => 'Specials: heading', 'where_used' => 'Home page specials section' ),
                    'specials_line' => array( 'type' => 'verb', 'label' => 'Specials: subheading', 'where_used' => 'Home page, under the specials heading' ),
                ),
            ),
            'booking' => array(
                'label' => 'Booking & action', 'tab' => 'booking',
                'intro' => 'The booking itself and the main call-to-action.',
                'terms' => array(
                    'booking' => array( 'type' => 'noun', 'label' => 'Booking (noun)', 'where_used' => 'Widget headings, confirmation, WhatsApp, CRM deal' ),
                    'book' => array( 'type' => 'verb', 'label' => 'Book (CTA verb)', 'where_used' => 'Primary booking button, prompts' ),
                    'business_place' => array( 'type' => 'noun', 'label' => 'Business location word', 'where_used' => 'Location wording' ),
                    'walk_in' => array( 'type' => 'verb', 'label' => 'Walk-in / direct booking (word)', 'where_used' => 'Source tag in Customers and Marketing, and the matching customer group name' ),
                ),
            ),
            'money' => array(
                'label' => 'Money', 'tab' => 'booking',
                'intro' => 'The word used for a part-payment collected during booking.',
                'terms' => array('advance' => array( 'type' => 'noun', 'label' => 'Advance / deposit', 'where_used' => 'Partial-payment step, invoice' )),
            ),
            'loyalty' => array(
                'label' => 'Loyalty', 'tab' => 'other',
                'intro' => 'Customer loyalty terminology used by the rewards integration.',
                'terms' => array(
                    'point' => array( 'type' => 'noun', 'label' => 'Point', 'where_used' => 'Client Portal balance and history' ),
                    'reward' => array( 'type' => 'noun', 'label' => 'Reward', 'where_used' => 'Client Portal rewards' ),
                ),
            ),
            'plans' => array(
                'label' => 'Plans & packages', 'tab' => 'other',
                'intro' => 'Words for prepaid visits, sessions or lessons a customer holds and spends on eligible bookings.',
                'terms' => array(
                    'plan' => array( 'type' => 'noun', 'label' => 'Plan', 'where_used' => 'Plans & packages screens, checkout card, Client Portal, emails' ),
                    'plan_unit' => array( 'type' => 'noun', 'label' => 'Plan unit (visit, session, lesson)', 'where_used' => 'Balances ("2 visits left"), checkout card, emails' ),
                ),
            ),
            'tags_crm' => array(
                'label' => 'CRM tags', 'tab' => 'crm',
                'intro' => 'Tags applied to customer records and deals. By default the New / Returning tags use your customer word (for example "Client - New"), the direct-booking tag uses your walk-in word and the plan tag uses your plan word; type a label here to override it.',
                'terms' => array(
                    'tag_customer_new' => array( 'type' => 'tag', 'label' => 'New customer', 'where_used' => 'Customers' ),
                    'tag_customer_returning' => array( 'type' => 'tag', 'label' => 'Returning customer', 'where_used' => 'Customers' ),
                    'tag_source_scheduled' => array( 'type' => 'tag', 'label' => 'Source: scheduled', 'where_used' => 'Customers' ),
                    'tag_source_immediate' => array( 'type' => 'tag', 'label' => 'Source: immediate', 'where_used' => 'Customers' ),
                    'tag_verified' => array( 'type' => 'tag', 'label' => 'Email verified', 'where_used' => 'Customers and Marketing (confirmed their email; this is not marketing consent)' ),
                    'tag_pending' => array( 'type' => 'tag', 'label' => 'Email not verified yet', 'where_used' => 'Customers and Marketing' ),
                    'tag_plan_member' => array( 'type' => 'tag', 'label' => 'Plan member', 'where_used' => 'Customers and Marketing (customers holding an active plan)' ),
                    'tag_plan_renewal' => array( 'type' => 'tag', 'label' => 'Plan renewal due', 'where_used' => 'Marketing (plan ends within 30 days, is nearly used up, or ended in the last 90 days). Use it to start a renewal campaign' ),
                ),
            ),
            'tags_mailerpress' => array(
                'label' => 'Marketing tags', 'tab' => 'mailerpress',
                'intro' => 'Tags applied to marketing contacts.',
                'terms' => array('tag_interest' => array( 'type' => 'tag', 'label' => 'Interest (prefix)', 'where_used' => 'MailerPress' )),
            ),
        );
        // The unit and fields of the customer profile, only for an industry that has one.
        $profile = \HVACB\Profiles\ProfileTypes::wording( BusinessContext::type() );
        if ( $profile ) {
            $terms = array();
            foreach ( $profile as $key => $one ) {
                $terms[ $key ] = array( 'type' => $one['noun'] ? 'noun' : 'verb', 'label' => $one['label'], 'where_used' => $one['noun'] ? 'Booking sheet, booking page, My account, emails' : 'Booking page, My account, saved details' );
            }
            $def['profile_fields'] = array(
                'label' => 'Customer profile', 'tab' => 'booking',
                'intro' => 'What a saved AC, vehicle or pet is called, and the name of each detail kept about it. Leave a box empty to use the starting word.',
                'terms' => $terms,
            );
        }
        return apply_filters( 'hvacb_terminology_registry', $def );
    }

    public static function groups_for_tab( $tab ) {
        $tab = sanitize_key( $tab ); $out = array();
        foreach ( self::definition() as $key => $group ) {
            $owner = sanitize_key( $group['tab'] ?? 'other' );
            if ( $owner === $tab || ( 'other' === $tab && ! array_key_exists( 'tab', $group ) ) ) { $out[ $key ] = $group;
            }
        }
        return $out;
    }

    public static function defaults( $industry = '' ) {
        $industry = sanitize_key( $industry ?: BusinessContext::type() );
        $nouns = BusinessConfiguration::industry_terminology( $industry );
        $place = self::place_defaults();
        $extras = self::industry_extras( $industry );
        $plan_words = self::plan_words( $industry );
        $noun = function ( $singular ) { return array( 'singular' => $singular, 'plural' => self::pluralize( $singular ) ); };
        $profile = array();
        foreach ( \HVACB\Profiles\ProfileTypes::wording( $industry ) as $key => $one ) {
            $profile[ $key ] = $one['default'];
        }
        return $profile + array(
            'staff' => $noun( $nouns['staff'] ?? 'Staff' ),
            'customer' => $noun( $nouns['customer'] ?? 'Customer' ),
            'service' => $noun( $nouns['service'] ?? 'Service' ),
            'category' => $noun( 'Category' ),
            'booking' => $noun( $nouns['booking'] ?? 'Booking' ),
            'book' => array( 'value' => $extras['book'] ),
            'walk_in' => array( 'value' => $extras['walk_in'] ),
            'business_place' => $noun( $place[ $industry ] ?? 'Business' ),
            'advance' => $noun( $extras['advance'] ),
            'point' => $noun( 'Point' ),
            'reward' => $noun( 'Reward' ),
            'plan' => $noun( $plan_words['plan'] ),
            'plan_unit' => $noun( $plan_words['plan_unit'] ),
            'specials_label' => array( 'value' => self::specials_words( $industry )['specials_label'] ),
            'specials_heading' => array( 'value' => self::specials_words( $industry )['specials_heading'] ),
            'specials_line' => array( 'value' => self::specials_words( $industry )['specials_line'] ),
            'tag_customer_new' => array( 'value' => ( $nouns['customer'] ?? 'Customer' ) . ' - New', 'enabled' => true ),
            'tag_customer_returning' => array( 'value' => ( $nouns['customer'] ?? 'Customer' ) . ' - Returning', 'enabled' => true ),
            'tag_source_scheduled' => array( 'value' => 'Source - Online', 'enabled' => true ),
            'tag_source_immediate' => array( 'value' => 'Source - ' . $extras['walk_in'], 'enabled' => true ),
            'tag_interest' => array( 'value' => 'Interest', 'enabled' => true ),
            'tag_verified' => array( 'value' => 'Verified', 'enabled' => true ),
            'tag_pending' => array( 'value' => 'Pending', 'enabled' => true ),
            'tag_plan_member' => array( 'value' => $plan_words['plan'] . ' member', 'enabled' => true ),
            'tag_plan_renewal' => array( 'value' => $plan_words['plan'] . ' renewal due', 'enabled' => true ),
        );
    }

    public static function type_of( $key ) {
        foreach ( self::definition() as $group ) { if ( isset( $group['terms'][ $key ]['type'] ) ) { return $group['terms'][ $key ]['type'];
        }
        }
        return '';
    }

    /**
     * Batch B (2.1), wired: called on essentially every page (any label render).
     * Cached per industry, invalidated via the version-key pattern rather than
     * wp_cache_flush_group() (WP 6.1+ only) so this works on any supported WP
     * version - see HVACB\Support\Cache::invalidate_group().
     */
    public static function resolved() {
        $type = BusinessContext::type();
        return Cache::remember(
            Cache::versioned_key( self::CACHE_GROUP, 'terminology_resolved:' . $type ),
            300,
            array( __CLASS__, 'compute_resolved' )
        );
    }

    public static function compute_resolved() {
        $config = BusinessConfiguration::get(); $industry = $config['industry']; $resolved = self::defaults( $industry );
        $saved = get_option( self::OPTION, array() ); $saved = is_array( $saved ) ? $saved : array();
        foreach ( $resolved as $key => $val ) {
            if ( ! isset( $saved[ $key ] ) || ! is_array( $saved[ $key ] ) ) { continue;
            }
            $ov = $saved[ $key ];
            if ( isset( $val['singular'] ) ) {
                if ( isset( $ov['singular'] ) && '' !== trim( (string) $ov['singular'] ) ) { $resolved[ $key ]['singular'] = (string) $ov['singular'];
                }
                if ( isset( $ov['plural'] ) && '' !== trim( (string) $ov['plural'] ) ) { $resolved[ $key ]['plural'] = (string) $ov['plural'];
                } elseif ( isset( $ov['singular'] ) && '' !== trim( (string) $ov['singular'] ) ) { $resolved[ $key ]['plural'] = self::pluralize( (string) $ov['singular'] );
                }
            } elseif ( array_key_exists( 'value', $val ) ) {
                if ( isset( $ov['value'] ) && '' !== trim( (string) $ov['value'] ) ) { $resolved[ $key ]['value'] = (string) $ov['value'];
                }
                if ( array_key_exists( 'enabled', $val ) ) { $resolved[ $key ]['enabled'] = ! empty( $ov['enabled'] );
                }
            }
        }

        // Tags that are built from a word follow that word (the customer noun, the walk-in
        // word, the plan word) unless the owner saved an explicit label for the tag itself.
        $follows = array(
            'tag_customer_new'       => array( 'customer', 'singular', '%s - New' ),
            'tag_customer_returning' => array( 'customer', 'singular', '%s - Returning' ),
            'tag_source_immediate'   => array( 'walk_in', 'value', 'Source - %s' ),
            'tag_plan_member'        => array( 'plan', 'singular', '%s member' ),
            'tag_plan_renewal'       => array( 'plan', 'singular', '%s renewal due' ),
        );
        foreach ( $follows as $tag_key => $rule ) {
            list( $word_key, $part, $format ) = $rule;
            if ( ! isset( $resolved[ $tag_key ], $resolved[ $word_key ][ $part ] ) ) { continue;
            }
            if ( isset( $saved[ $tag_key ]['value'] ) && '' !== trim( (string) $saved[ $tag_key ]['value'] ) ) { continue;
            }
            $resolved[ $tag_key ]['value'] = sprintf( $format, $resolved[ $word_key ][ $part ] );
        }
        return $resolved;
    }

    public static function singular( $key ) { $r = self::resolved(); return $r[ $key ]['singular'] ?? ( $r[ $key ]['value'] ?? ucfirst( str_replace( '_', ' ', (string) $key ) ) ); }
    public static function plural( $key ) { $r = self::resolved(); return $r[ $key ]['plural'] ?? self::singular( $key ); }
    public static function verb( $key ) { $r = self::resolved(); return $r[ $key ]['value'] ?? ucfirst( (string) $key ); }
    public static function label( $key, $count = 1 ) { $r = self::resolved(); if ( ! isset( $r[ $key ] ) ) { return ucfirst( str_replace( '_', ' ', (string) $key ) );
    } if ( isset( $r[ $key ]['singular'] ) ) { return ( (int) $count === 1 ) ? $r[ $key ]['singular'] : $r[ $key ]['plural'];
    } return $r[ $key ]['value'] ?? ''; }
    public static function tag_label( $key ) { $r = self::resolved(); return $r[ $key ]['value'] ?? ''; }
    public static function tag_enabled( $key ) { $r = self::resolved(); return ! empty( $r[ $key ]['enabled'] ); }

    public static function save( array $input ) {
        $industry = BusinessConfiguration::get()['industry']; $defaults = self::defaults( $industry ); $saved = get_option( self::OPTION, array() ); $out = is_array( $saved ) ? $saved : array();
        foreach ( self::definition() as $group ) { foreach ( $group['terms'] as $key => $meta ) {
            if ( ! array_key_exists( $key, $input ) ) { continue;
            } $in = is_array( $input[ $key ] ) ? $input[ $key ] : array(); $type = $meta['type'] ?? 'noun';
            if ( 'noun' === $type ) { $entry = array(); if ( isset( $in['singular'] ) ) { $s = sanitize_text_field( $in['singular'] ); if ( '' !== $s ) { $entry['singular'] = $s;
            } } if ( isset( $in['plural'] ) ) { $p = sanitize_text_field( $in['plural'] ); if ( '' !== $p ) { $entry['plural'] = $p;
            } } if ( $entry ) { $out[ $key ] = $entry; } else { unset( $out[ $key ] );
            } }
            elseif ( 'verb' === $type ) { $v = isset( $in['value'] ) ? sanitize_text_field( $in['value'] ) : ''; if ( '' !== $v ) { $out[ $key ] = array( 'value' => $v ); } else { unset( $out[ $key ] );
            } }
            elseif ( 'tag' === $type ) { $v = isset( $in['value'] ) ? sanitize_text_field( $in['value'] ) : ( $defaults[ $key ]['value'] ?? '' ); $out[ $key ] = array( 'value' => ( '' !== $v ? $v : ( $defaults[ $key ]['value'] ?? '' ) ), 'enabled' => ! empty( $in['enabled'] ) ); }
        }
        }
        $result = update_option( self::OPTION, $out, false ) ? $out : self::compute_resolved();
        Cache::invalidate_group( self::CACHE_GROUP );
        return $result;
    }

    public static function reset_tab( $tab ) {
        $saved = get_option( self::OPTION, array() ); $saved = is_array( $saved ) ? $saved : array();
        foreach ( self::groups_for_tab( $tab ) as $group ) { foreach ( array_keys( $group['terms'] ) as $key ) { unset( $saved[ $key ] );
        }
        }
        update_option( self::OPTION, $saved, false );
        Cache::invalidate_group( self::CACHE_GROUP );
    }
}
