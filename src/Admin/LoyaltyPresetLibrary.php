<?php
namespace HVACB\Admin;

use HVACB\Growth\RewardsService;
use HVACB\Loyalty\UnifiedRuleStore;
use HVACB\Loyalty\RewardEligibility;

defined( 'ABSPATH' ) || exit;

/**
 * Ready-to-customize, multi-industry retention presets.
 * No database writes occur during discovery / preview.
 * Benefits are credited only through the existing completed-and-paid engine.
 */
final class LoyaltyPresetLibrary {
    public static function catalogue(): array {
        return array(
            'welcome_return' => array(
                'name' => 'Welcome & Return',
                'goal' => 'Turn a first-time service booking into a second visit',
                'summary' => 'Complimentary first-order service, a return voucher and regular points',
                'icon' => '👋', 'requires_free' => true, 'requires_services' => false,
            ),
            'order_booster' => array(
                'name' => 'Order Value Booster',
                'goal' => 'Increase the value of each eligible booking',
                'summary' => 'Three spending thresholds; only the highest qualifying reward',
                'icon' => '📈', 'requires_free' => false, 'requires_services' => false,
            ),
            'seasonal_care' => array(
                'name' => 'Seasonal Care',
                'goal' => 'Build a repeat maintenance habit',
                'summary' => 'Selected-service visits unlock points, a capped discount and a free inspection',
                'icon' => '🛠️', 'requires_free' => true, 'requires_services' => true,
            ),
            'loyalty_milestones' => array(
                'name' => 'Loyalty Milestones',
                'goal' => 'Make long-term customer loyalty visible and rewarding',
                'summary' => 'Visit 2, 3 and 5 unlock three different future benefits',
                'icon' => '🏆', 'requires_free' => false, 'requires_services' => false,
            ),
            'service_growth' => array(
                'name' => 'Service Growth',
                'goal' => 'Encourage repeat purchases of relevant services',
                'summary' => 'Product-specific bonus points, spend incentive and repeat-service voucher',
                'icon' => '✨', 'requires_free' => false, 'requires_services' => true,
            ),
        );
    }

    private static function rounded( float $amount ): float {
        return max( 1, (float) round( $amount ) );
    }

    /**
     * @return array|\WP_Error includes metadata, point policy and editable offer fields.
     * $average is an editable planning estimate in the configured store currency; no prior bookings are required.
     */
    public static function build( string $key, float $average, int $free_service = 0, array $services = array() ) {
        $all = self::catalogue();
        if ( ! isset( $all[$key] ) ) { return new \WP_Error( 'preset_invalid', 'Choose an available loyalty program.' );
        }
        if ( ! is_finite( $average ) || $average < 1 || $average > 10000000 ) {
            return new \WP_Error( 'preset_average', 'Enter a positive expected booking amount in your store currency.' );
        }
        $include = RewardEligibility::ids( $services );
        $info = $all[$key];
        if ( $info['requires_free'] || $info['requires_services'] ) {
            $catalogue = RewardCatalogueEditor::services();
            if ( $info['requires_free'] && ( ! isset( $catalogue[$free_service] ) ||
                ! RewardsService::variation_ok( $free_service ) ) ) {
                return new \WP_Error( 'preset_service', 'Choose the complimentary service before applying this program.' );
            }
            if ( $info['requires_services'] && ( ! $include || array_diff( $include, array_map( 'intval', array_keys( $catalogue ) ) ) ) ) {
                return new \WP_Error( 'preset_service', 'Select the services that count toward this program.' );
            }
        }
        $common = array( 'activate_now' => 0, 'max_per_customer' => 1, 'valid_days' => 180 );
        $offers = array();
        if ( 'welcome_return' === $key ) {
            $offers[] = array_merge( $common, array(
                'title' => 'First Booking · Complimentary Service',
                'description' => 'One complimentary service on the first eligible booking.',
                'kind' => 'free', 'trigger' => 'first_booking', 'free_variation' => $free_service,
                'min_amount' => self::rounded( $average * .8 ),
            ) );
            $offers[] = array_merge( $common, array(
                'title' => 'Thank You · Return Booking Credit',
                'description' => 'A thank-you voucher for the next eligible booking.',
                'kind' => 'amount', 'amount' => self::rounded( $average * .06 ),
                'trigger' => 'visit', 'visit' => 1, 'valid_days' => 180,
            ) );
        } elseif ( 'order_booster' === $key ) {
            // The controller substitutes a unique group for this application.
            foreach ( array(
                array( .75, .06, 'Starter threshold' ),
                array( 1.00, .095, 'Next reward level' ),
                array( 1.40, .15, 'Highest reward level' ),
            ) as $tier ) {
                $threshold = self::rounded( $average * $tier[0] );
                $offers[] = array_merge( $common, array(
                    'title' => 'Order Booster · ' . $tier[2],
                    'description' => 'Earn this credit on a future booking; highest eligible tier only.',
                    'kind' => 'amount', 'amount' => self::rounded( $average * $tier[1] ),
                    'trigger' => 'spend', 'min_amount' => $threshold, 'tier_group' => 'preset_order_booster',
                    'max_per_customer' => 0, 'valid_days' => 180,
                ) );
            }
        } elseif ( 'seasonal_care' === $key ) {
            $offers[] = array_merge( $common, array(
                'title' => 'Seasonal Care · First Service Bonus',
                'kind' => 'points', 'points' => 75, 'trigger' => 'service_visits',
                'visit' => 1, 'include' => $include,
            ) );
            $offers[] = array_merge( $common, array(
                'title' => 'Seasonal Care · Second Visit Reward',
                'kind' => 'percentage', 'percent' => 7,
                'max_discount' => self::rounded( $average * .12 ),
                'trigger' => 'service_visits', 'visit' => 2,
                'include' => $include, 'redeem_include' => $include,
            ) );
            $offers[] = array_merge( $common, array(
                'title' => 'Seasonal Care · Third Visit Inspection',
                'kind' => 'free', 'free_variation' => $free_service,
                'trigger' => 'service_visits', 'visit' => 3, 'include' => $include,
                'valid_days' => 180,
            ) );
        } elseif ( 'loyalty_milestones' === $key ) {
            $offers[] = array_merge( $common, array(
                'title' => 'Loyal Customer · Second Visit Credit',
                'kind' => 'amount', 'amount' => self::rounded( $average * .07 ),
                'trigger' => 'visit', 'visit' => 2, 'valid_days' => 365,
            ) );
            $offers[] = array_merge( $common, array(
                'title' => 'Loyal Customer · Third Visit Points',
                'kind' => 'points', 'points' => 100,
                'trigger' => 'visit', 'visit' => 3,
            ) );
            $offers[] = array_merge( $common, array(
                'title' => 'Loyal Customer · Fifth Visit Recognition',
                'kind' => 'percentage', 'percent' => 10,
                'max_discount' => self::rounded( $average * .17 ),
                'trigger' => 'visit', 'visit' => 5, 'valid_days' => 365,
            ) );
        } else { // service_growth
            $offers[] = array_merge( $common, array(
                'title' => 'Selected Service · Bonus Points',
                'kind' => 'points', 'points' => 60, 'trigger' => 'booking',
                'include' => $include, 'max_per_customer' => 0,
            ) );
            $offers[] = array_merge( $common, array(
                'title' => 'Selected Service · Higher Order Credit',
                'kind' => 'amount', 'amount' => self::rounded( $average * .08 ),
                'trigger' => 'spend', 'min_amount' => self::rounded( $average * 1.2 ),
                'include' => $include, 'max_per_customer' => 0,
                'valid_days' => 180,
            ) );
            $offers[] = array_merge( $common, array(
                'title' => 'Selected Service · Repeat Visit Benefit',
                'kind' => 'percentage', 'percent' => 8,
                'max_discount' => self::rounded( $average * .14 ),
                'trigger' => 'service_visits', 'visit' => 2,
                'include' => $include, 'redeem_include' => $include,
                'valid_days' => 180,
            ) );
        }
        return array( 'key' => $key, 'info' => $info, 'average' => $average,
            'free_service' => $free_service, 'services' => $include,
            'program' => array(
                'earning_mode' => 'percentage', 'earning_percentage' => 1,
                'balance_redeem_enabled' => true, 'redeem_percentage' => 25,
                'redeem_require_otp' => true, 'earn_trigger' => 'completed_and_paid',
                'voucher_stack_policy' => 'single', 'points_expiry_days' => 0,
                'plan_purchase_points' => false,
            ),
            'offers' => $offers,
        );
    }
}
