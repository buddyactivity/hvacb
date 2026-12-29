<?php
namespace HVACB\Growth;

use HVACB\Loyalty\RewardEligibility;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Both referral recipients use the existing Win-Back/native reward vocabulary.
 * Currency fields are stored in major units and converted using store decimals.
 * A friend's voucher/points/free service is issued AFTER completed paid booking.
 */
final class ReferralBenefitOptions {
    public static function default_for( string $side, array $settings = array() ): array {
        if ( 'friend' === $side ) {
            return array( 'kind' => 'percentage',
                'percent' => (float) ( $settings['friend_percent'] ?? 5 ),
                'cap' => (float) ( $settings['friend_cap_minor'] ?? 20000 ) / ( 10 ** Currency::decimals() ),
                'valid_days' => 30 );
        }
        return array( 'kind' => 'points',
            'points' => absint( $settings['referral_points'] ?? 150 ),
            'valid_days' => 30 );
    }

    public static function for_side( string $side, array $raw ): array {
        $key = 'referrer' === $side ? 'referrer_benefit' : 'friend_benefit';
        $defaults = self::default_for( $side, $raw );
        if ( empty( $raw[$key] ) || ! is_array( $raw[$key] ) ) { return $defaults;
        }
        $candidate = array_merge( $defaults, $raw[$key] );
        return self::valid( $candidate ) ? $candidate : $defaults;
    }

    public static function kind( array $benefit ): string {
        if ( 'points' === ( $benefit['kind'] ?? '' ) ) { return 'points';
        }
        return WinBackRewardOptions::kind( self::voucher( $benefit, 'rw_referral_preview' ) );
    }

    public static function valid( array $b ): bool {
        $type = (string) ( $b['kind'] ?? '' );
        if ( 'points' === $type ) { return (int) ( $b['points'] ?? 0 ) >= 1 && (int) ( $b['points'] ?? 0 ) <= 100000;
        }
        $days = (int) ( $b['valid_days'] ?? 0 );
        if ( $days < 1 || $days > 3650 ) { return false;
        }
        if ( 'amount' === $type ) { return (float) ( $b['amount'] ?? 0 ) > 0 && (float) ( $b['amount'] ?? 0 ) <= 1000000;
        }
        if ( 'percentage' === $type ) {
            return (float) ( $b['percent'] ?? 0 ) > 0 && (float) ( $b['percent'] ?? 0 ) <= 100 &&
                (float) ( $b['cap'] ?? 0 ) > 0 && (float) ( $b['cap'] ?? 0 ) <= 1000000;
        }
        if ( 'free' === $type ) { return RewardsService::variation_ok( (int) ( $b['variation_id'] ?? 0 ) );
        }
        return false;
    }

    public static function from_post( string $side, array $post ) {
        if ( ! in_array( $side, array( 'referrer','friend' ), true ) ) {
            return new \WP_Error( 'growth_invalid', 'Invalid recipient.' );
        }
        $key = sanitize_key( (string) ( $post[$side.'_kind'] ?? '' ) );
        $b = array( 'kind' => $key );
        if ( 'points' === $key ) {
            $v = $post[$side.'_points'] ?? '';
            if ( ! is_scalar( $v ) || ! preg_match( '/^\d+$/D', (string) $v ) ) {
                return new \WP_Error( 'growth_invalid', 'Enter valid loyalty points.' );
            }
            $b['points'] = absint( $v );
        } else {
            $days = $post[$side.'_valid_days'] ?? '30';
            if ( ! is_scalar( $days ) || ! preg_match( '/^\d+$/D', (string) $days ) ) {
                return new \WP_Error( 'growth_invalid', 'Choose valid reward expiry.' );
            }
            $b['valid_days'] = absint( $days );
            if ( 'amount' === $key ) {
                $v = $post[$side.'_amount'] ?? null;
                if ( ! is_scalar( $v ) || ! is_numeric( (string) $v ) ) { return new \WP_Error( 'growth_invalid', 'Enter a valid discount.' );
                }
                $b['amount'] = (float) $v;
            } elseif ( 'percentage' === $key ) {
                $v = $post[$side.'_percent'] ?? null;
                $cap = $post[$side.'_cap'] ?? null;
                if ( ! is_scalar( $v ) || ! is_scalar( $cap ) || ! is_numeric( (string) $v ) || ! is_numeric( (string) $cap ) ) {
                    return new \WP_Error( 'growth_invalid', 'Enter a valid percent and monetary cap.' );
                }
                $b['percent'] = (float) $v;
                $b['cap'] = (float) $cap;
            } elseif ( 'free' === $key ) {
                $b['variation_id'] = absint( $post[$side.'_variation_id'] ?? 0 );
            }
        }
        if ( ! self::valid( $b ) ) { return new \WP_Error( 'growth_invalid', 'Choose a valid reward and an existing one-time service if applicable.' );
        }
        return $b;
    }

    public static function voucher( array $b, string $id ): array {
        $base = array(
            'id' => $id, 'label' => 'Referral reward', 'description' => 'Verified referral benefit',
            'cost' => 0, 'claimable' => false, 'active' => true,
            'valid_days' => absint( $b['valid_days'] ?? 30 ),
            'eligible_variations' => array(), 'excluded_variations' => array(),
        );
        if ( 'amount' === $b['kind'] ) { return $base + array( 'type' => 'fixed_discount', 'value' => (float) $b['amount'] );
        }
        if ( 'percentage' === $b['kind'] ) { return $base + array(
            'type' => 'percentage_discount', 'percent' => (float) $b['percent'], 'max_discount' => (float) $b['cap'] );
        }
        if ( 'free' === $b['kind'] ) { return $base + array( 'type' => 'free_addon', 'variation_id' => (int) $b['variation_id'] );
        }
        return array();
    }

    public static function discount_minor( array $b, int $eligible_minor ): int {
        if ( $eligible_minor < 1 ) { return 0;
        }
        if ( 'amount' === ( $b['kind'] ?? '' ) ) {
            return min( $eligible_minor, max( 0, (int) round( (float) $b['amount'] * ( 10 ** Currency::decimals() ) ) ) );
        }
        if ( 'percentage' === ( $b['kind'] ?? '' ) ) {
            return min( $eligible_minor, max( 0, (int) round( (float) $b['cap'] * ( 10 ** Currency::decimals() ) ) ),
                max( 0, (int) round( $eligible_minor * (float) $b['percent'] / 100 ) ) );
        }
        // Points and free-service voucher are issued after verified completion,
        // not a fabricated discount or unpriced complimentary checkout line.
        return 0;
    }
}
