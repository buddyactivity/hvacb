<?php
namespace HVACB\Growth;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;
use HVACB\Core\IndustryProfile;
use HVACB\Core\RegionProfile;
use HVACB\Core\TerminologyRegistry;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class LoyaltyProgramCatalog {

    public static function industry() {
        return BusinessContext::type();
    }

    public static function industry_label( $industry = '' ) {
        $industry = sanitize_key( $industry ?: self::industry() );
        $industries = BusinessConfiguration::industries();
        return $industries[ $industry ] ?? $industries['generic'];
    }

    public static function templates( $industry = '' ) {
        $industry = sanitize_key( $industry ?: self::industry() );
        $profile = self::profile( $industry );
        $events = self::earning_events();

        return array(
            'simple' => array(
                'label' => 'Simple Rewards',
                'description' => 'A straightforward points program for completed bookings.',
                'booking_points' => 10,
                'earning_events' => $events,
                'milestones' => array(),
                'rewards' => $profile['rewards'],
            ),
            'loyalty' => array(
                'label' => 'Customer Loyalty',
                'description' => 'Reward customers for returning and reaching visit milestones.',
                'booking_points' => 10,
                'earning_events' => $events,
                'milestones' => self::milestones( $industry ),
                'rewards' => $profile['rewards'],
            ),
        );
    }

    /**
     * Visit milestones for the industry (how many bookings earn a bonus). How
     * often customers return depends on the business, so the counts come from
     * IndustryProfile; the label uses the business's own booking word.
     */
    public static function milestones( $industry = '' ) {
        $industry = sanitize_key( $industry ?: self::industry() );
        $word = 'booking';
        try {
            $word = strtolower( (string) TerminologyRegistry::singular( 'booking' ) ) ?: 'booking';
        } catch ( \Throwable $e ) {
            $word = 'booking';
        }

        $out = array();
        foreach ( IndustryProfile::milestones( $industry ) as $row ) {
            $out[] = array( 'visit' => (int) $row[0], 'every' => 0, 'type' => 'points', 'points' => (int) $row[1], 'reward' => '', 'label' => self::ordinal( (int) $row[0] ) . ' ' . $word );
        }
        return $out;
    }

    /** 1 => "First", 2 => "2nd", 5 => "5th", 11 => "11th", 21 => "21st". */
    private static function ordinal( $n ) {
        if ( 1 === $n ) { return 'First';
        }
        $mod100 = $n % 100;
        if ( $mod100 >= 11 && $mod100 <= 13 ) { return $n . 'th';
        }
        switch ( $n % 10 ) {
            case 1: return $n . 'st';
            case 2: return $n . 'nd';
            case 3: return $n . 'rd';
        }
        return $n . 'th';
    }

    public static function earning_events() {
        return array(
            array( 'key' => 'account_created', 'label' => 'Create an account', 'points' => 25 ),
            array( 'key' => 'profile_completed', 'label' => 'Complete profile', 'points' => 25 ),
            array( 'key' => 'review_feedback', 'label' => 'Review / feedback', 'points' => 25 ),
            array( 'key' => 'successful_referral', 'label' => 'Successful referral', 'points' => 100 ),
            array( 'key' => 'birthday', 'label' => 'Birthday', 'points' => 50 ),
            array( 'key' => 'customer_anniversary', 'label' => 'Customer anniversary', 'points' => 50 ),
        );
    }

    public static function profile( $industry = '' ) {
        $industry = sanitize_key( $industry ?: self::industry() );

        $profiles = array(
            'salon' => array(
                'earning_label' => 'Completed appointment',
                'milestone_label' => 'Visit milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹100 OFF', 'value' => 100, 'cost' => 200 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹250 OFF', 'value' => 250, 'cost' => 500 ),
                    array( 'type' => 'free_addon', 'label' => 'Free add-on service', 'variation_id' => 0, 'cost' => 750 ),
                ),
            ),
            'automotive' => array(
                'earning_label' => 'Completed service appointment',
                'milestone_label' => 'Service milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹250 OFF service', 'value' => 250, 'cost' => 500 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹500 OFF service', 'value' => 500, 'cost' => 1000 ),
                    array( 'type' => 'free_addon', 'label' => 'Free basic check-up', 'variation_id' => 0, 'cost' => 750 ),
                ),
            ),
            'driving-school' => array(
                'earning_label' => 'Completed lesson',
                'milestone_label' => 'Lesson milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹100 OFF lesson', 'value' => 100, 'cost' => 250 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹250 OFF lesson package', 'value' => 250, 'cost' => 500 ),
                ),
            ),
            'pet-services' => array(
                'earning_label' => 'Completed appointment',
                'milestone_label' => 'Visit milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹100 OFF', 'value' => 100, 'cost' => 250 ),
                    array( 'type' => 'free_addon', 'label' => 'Free add-on service', 'variation_id' => 0, 'cost' => 750 ),
                ),
            ),
            'electrician' => array(
                'earning_label' => 'Completed service request',
                'milestone_label' => 'Service milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹250 OFF', 'value' => 250, 'cost' => 500 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹500 OFF', 'value' => 500, 'cost' => 1000 ),
                ),
            ),
            'plumber' => array(
                'earning_label' => 'Completed service request',
                'milestone_label' => 'Service milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹250 OFF', 'value' => 250, 'cost' => 500 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹500 OFF', 'value' => 500, 'cost' => 1000 ),
                ),
            ),
            'hvac' => array(
                'earning_label' => 'Completed service request',
                'milestone_label' => 'Service milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹250 OFF service', 'value' => 250, 'cost' => 500 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹500 OFF service', 'value' => 500, 'cost' => 1000 ),
                    array( 'type' => 'free_addon', 'label' => 'Free basic inspection', 'variation_id' => 0, 'cost' => 750 ),
                ),
            ),
            'lawyer' => array(
                'earning_label' => 'Completed consultation',
                'milestone_label' => 'Client milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹500 OFF consultation', 'value' => 500, 'cost' => 1000 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹1,000 OFF', 'value' => 1, 'cost' => 2000 ),
                ),
            ),
            'photographer' => array(
                'earning_label' => 'Completed project',
                'milestone_label' => 'Project milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹500 OFF', 'value' => 500, 'cost' => 1000 ),
                    array( 'type' => 'percentage_discount', 'label' => '10% OFF', 'cost' => 2000 ),
                ),
            ),
            'pest-control' => array(
                'earning_label' => 'Completed service appointment',
                'milestone_label' => 'Service milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹250 OFF', 'value' => 250, 'cost' => 500 ),
                    array( 'type' => 'free_addon', 'label' => 'Free follow-up inspection', 'variation_id' => 0, 'cost' => 1000 ),
                ),
            ),
            'real-estate' => array(
                'earning_label' => 'Completed enquiry / appointment',
                'milestone_label' => 'Client milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹500 service credit', 'value' => 500, 'cost' => 1000 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹1,000 service credit', 'value' => 1, 'cost' => 2000 ),
                ),
            ),
            'generic' => array(
                'earning_label' => 'Completed booking',
                'milestone_label' => 'Booking milestones',
                'rewards' => array(
                    array( 'type' => 'fixed_discount', 'label' => '₹100 OFF', 'value' => 100, 'cost' => 200 ),
                    array( 'type' => 'fixed_discount', 'label' => '₹250 OFF', 'value' => 250, 'cost' => 500 ),
                ),
            ),
        );

        return self::localise( $profiles[ $industry ] ?? $profiles['generic'] );
    }

    /**
     * Reward labels are written in rupees (for example "₹250 OFF"). For another
     * country the amount is scaled to a tidy local value and shown with the
     * currency symbol ("£5 OFF"). The points cost stays the same. India is
     * returned untouched.
     */
    private static function localise( array $profile ) {
        if ( 1.0 === RegionProfile::money_scale() || empty( $profile['rewards'] ) ) { return $profile;
        }
        $symbol = Currency::symbol();
        foreach ( $profile['rewards'] as $i => $reward ) {
            $profile['rewards'][ $i ]['label'] = preg_replace_callback(
                '/\x{20B9}([0-9][0-9,]*)/u',
                function ( $m ) use ( $symbol ) {
                    return $symbol . number_format( RegionProfile::scale_money( (int) str_replace( ',', '', $m[1] ) ) );
                },
                (string) $reward['label']
            );
        }
        return $profile;
    }

    public static function get_template( $template, $industry = '' ) {
        $templates = self::templates( $industry );
        return $templates[ sanitize_key( $template ) ] ?? $templates['simple'];
    }
}
