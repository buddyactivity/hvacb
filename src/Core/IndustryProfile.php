<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Per-industry starting values: campaign wording, default booking locations,
 * loyalty milestones and loyalty setup defaults. Same code and data model for every
 * industry; only words and starting values change. Filterable by platform operators.
 */
final class IndustryProfile {

    /** Values owned by this class. Filterable for platform operators. */
    private static function data(): array {
        static $data = null;
        if ( null !== $data ) { return $data;
        }

        $data = array(
            /*
             * How campaign programs are named. Names are built from these
             * parts, so a new industry needs one short line (or none: a
             * sensible name is derived from its own words).
             *   tier      : VIP / Preferred / Priority
             *   high      : word before "Client Appreciation" (High-Value or the tier)
             *   who       : the customer word used in campaign names
             *   rewards   : the loyalty programme word ("Beauty Rewards Welcome")
             *   milestone : the milestone word ("Project Milestone")
             */
            'voices' => array(
                'salon'          => array( 'tier' => 'VIP',       'high' => 'High-Value', 'who' => 'Client',    'rewards' => 'Beauty',   'milestone' => 'Client' ),
                'automotive'     => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Customer',  'rewards' => 'Service',  'milestone' => 'Service' ),
                'driving-school' => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Student',   'rewards' => 'Student',  'milestone' => 'Student' ),
                'pet-services'   => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Pet Owner', 'rewards' => 'Pet Care', 'milestone' => 'Pet Care' ),
                'electrician'    => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Customer',  'rewards' => 'Service',  'milestone' => 'Service' ),
                'plumber'        => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Customer',  'rewards' => 'Service',  'milestone' => 'Service' ),
                'hvac'           => array( 'tier' => 'Priority',  'high' => 'Priority',   'who' => 'Customer',  'rewards' => 'HVAC',     'milestone' => 'Service' ),
                'lawyer'         => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Client',    'rewards' => 'Client',   'milestone' => 'Client' ),
                'photographer'   => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Client',    'rewards' => 'Client',   'milestone' => 'Project' ),
                'pest-control'   => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Customer',  'rewards' => 'Service',  'milestone' => 'Service' ),
                'real-estate'    => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Client',    'rewards' => 'Client',   'milestone' => 'Client' ),
                'hotel'          => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Guest',     'rewards' => 'Stay',     'milestone' => 'Stay' ),
                'restaurant'     => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Guest',     'rewards' => 'Dining',   'milestone' => 'Visit' ),
                'cafe'           => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Customer',  'rewards' => 'Cafe',     'milestone' => 'Visit' ),
                'retail'         => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Customer',  'rewards' => 'Shopper',  'milestone' => 'Order' ),
                'pet-clinic'     => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Pet Owner', 'rewards' => 'Pet Care', 'milestone' => 'Visit' ),
                'packers-movers' => array( 'tier' => 'Preferred', 'high' => 'Preferred',  'who' => 'Customer',  'rewards' => 'Move',     'milestone' => 'Move' ),
            ),

            /*
             * Where services are delivered by default, until the owner saves
             * their own choice: at the business, at the customer, or both.
             */
            'booking_defaults' => array(
                'salon'          => array( 'service_locations' => array( 'business' ) ),
                'automotive'     => array( 'service_locations' => array( 'business', 'customer' ) ),
                'driving-school' => array( 'service_locations' => array( 'business', 'customer' ) ),
                'pet-services'   => array( 'service_locations' => array( 'business', 'customer' ) ),
                'electrician'    => array( 'service_locations' => array( 'customer' ) ),
                'plumber'        => array( 'service_locations' => array( 'customer' ) ),
                'hvac'           => array( 'service_locations' => array( 'customer' ) ),
                'lawyer'         => array( 'service_locations' => array( 'business' ) ),
                'photographer'   => array( 'service_locations' => array( 'business', 'customer' ) ),
                'pest-control'   => array( 'service_locations' => array( 'customer' ) ),
                'real-estate'    => array( 'service_locations' => array( 'business', 'customer' ) ),
                'hotel'          => array( 'service_locations' => array( 'business' ) ),
                'restaurant'     => array( 'service_locations' => array( 'business' ) ),
                'cafe'           => array( 'service_locations' => array( 'business' ) ),
                'retail'         => array( 'service_locations' => array( 'business' ) ),
                'pet-clinic'     => array( 'service_locations' => array( 'business' ) ),
                'packers-movers' => array( 'service_locations' => array( 'customer' ) ),
                'generic'        => array( 'service_locations' => array( 'business', 'customer' ) ),
            ),

            /*
             * Loyalty milestones (bookings => bonus points) come in a few
             * plans, because how often a customer returns depends on the
             * kind of business. Each industry points at one plan.
             */
            'milestone_plans' => array(
                'frequent'     => array( array( 1, 50 ), array( 5, 100 ), array( 10, 250 ), array( 25, 500 ) ),
                'course'       => array( array( 1, 50 ), array( 8, 150 ), array( 20, 400 ) ),
                'periodic'     => array( array( 1, 50 ), array( 3, 100 ), array( 6, 250 ), array( 12, 500 ) ),
                'occasional'   => array( array( 1, 50 ), array( 2, 100 ), array( 4, 250 ), array( 8, 500 ) ),
                'professional' => array( array( 1, 50 ), array( 2, 100 ), array( 5, 250 ) ),
            ),
            'milestone_plan_for' => array(
                'salon'          => 'frequent',
                'pet-services'   => 'frequent',
                'driving-school' => 'course',
                'automotive'     => 'periodic',
                'pest-control'   => 'periodic',
                'electrician'    => 'occasional',
                'plumber'        => 'occasional',
                'hvac'           => 'occasional',
                'lawyer'         => 'professional',
                'photographer'   => 'professional',
                'real-estate'    => 'professional',
                'hotel'          => 'occasional',
                'restaurant'     => 'frequent',
                'cafe'           => 'frequent',
                'retail'         => 'frequent',
                'pet-clinic'     => 'periodic',
                'packers-movers' => 'professional',
                'generic'        => 'frequent',
            ),

            /*
             * Loyalty setup starting points (the setup wizard shows these and the owner changes them).
             *   goal          : 'points' (points on spend) or 'punch' (every Nth visit earns a reward)
             *   rate          : percent of spend returned, a cost-conscious starting value
             *   punch_visits  : visits per reward for a punch card
             *   visit_word    : what one qualifying visit is called when the wording is not the business's own booking word
             */
            'loyalty' => array(
                'salon'          => array( 'goal' => 'punch',  'rate' => 5.0, 'punch_visits' => 5 ),
                'automotive'     => array( 'goal' => 'points', 'rate' => 3.0, 'punch_visits' => 3 ),
                'driving-school' => array( 'goal' => 'points', 'rate' => 3.0, 'punch_visits' => 8 ),
                'pet-services'   => array( 'goal' => 'punch',  'rate' => 4.0, 'punch_visits' => 4 ),
                'electrician'    => array( 'goal' => 'points', 'rate' => 2.0, 'punch_visits' => 3 ),
                'plumber'        => array( 'goal' => 'points', 'rate' => 2.0, 'punch_visits' => 3 ),
                'hvac'           => array( 'goal' => 'points', 'rate' => 2.0, 'punch_visits' => 3 ),
                'lawyer'         => array( 'goal' => 'points', 'rate' => 1.0, 'punch_visits' => 5 ),
                'photographer'   => array( 'goal' => 'points', 'rate' => 3.0, 'punch_visits' => 4 ),
                'pest-control'   => array( 'goal' => 'points', 'rate' => 3.0, 'punch_visits' => 3 ),
                'real-estate'    => array( 'goal' => 'points', 'rate' => 1.0, 'punch_visits' => 5 ),
                'hotel'          => array( 'goal' => 'points', 'rate' => 5.0, 'punch_visits' => 2 ),
                'restaurant'     => array( 'goal' => 'points', 'rate' => 5.0, 'punch_visits' => 5 ),
                'cafe'           => array( 'goal' => 'punch',  'rate' => 5.0, 'punch_visits' => 8 ),
                'retail'         => array( 'goal' => 'points', 'rate' => 3.0, 'punch_visits' => 5 ),
                'pet-clinic'     => array( 'goal' => 'points', 'rate' => 2.0, 'punch_visits' => 4 ),
                'packers-movers' => array( 'goal' => 'points', 'rate' => 2.0, 'punch_visits' => 2 ),
                'generic'        => array( 'goal' => 'points', 'rate' => 3.0, 'punch_visits' => 5 ),
            ),
        );

        $filtered = apply_filters( 'hvacb_industry_profile_data', $data );
        return $data = is_array( $filtered ) ? $filtered : $data;
    }

    // --- values owned here ---------------------------------------------------



    /** Where services are delivered until the owner chooses: a list of 'business' and/or 'customer'. */
    public static function service_locations( string $industry ): array {
        $industry = sanitize_key( $industry );
        $data = self::data()['booking_defaults'];
        $list = $data[ $industry ]['service_locations'] ?? $data['generic']['service_locations'] ?? array( 'business', 'customer' );
        $list = array_values( array_intersect( array( 'business', 'customer' ), array_map( 'sanitize_key', (array) $list ) ) );
        return $list ? $list : array( 'business' );
    }

    /** Loyalty milestones for an industry as a list of array( bookings, points ), fewest bookings first. */
    public static function milestones( string $industry ): array {
        $industry = sanitize_key( $industry );
        $data = self::data();
        $plan = $data['milestone_plan_for'][ $industry ] ?? ( $data['milestone_plan_for']['generic'] ?? 'frequent' );
        $rows = $data['milestone_plans'][ $plan ] ?? array();
        usort( $rows, static function ( $a, $b ) { return $a[0] <=> $b[0]; } );
        return $rows;
    }

}
