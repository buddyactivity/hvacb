<?php
namespace HVACB\Growth;

use HVACB\Loyalty\RewardEligibility;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Win-Back reuses the normal RewardsService catalogue, RewardIssuer snapshot
 * and RewardApplier discount logic. Only the qualifying event is Win-Back.
 * No duplicate UnifiedRuleStore entry is created.
 */
final class WinBackRewardOptions {
    const ID = 'rw_winback_return';

    public static function current(): ?array {
        foreach ( (array) ( RewardsService::configuration()['rewards'] ?? array() ) as $reward ) {
            if ( self::ID === (string) ( $reward['id'] ?? '' ) ) { return $reward;
            }
        }
        return null;
    }

    public static function kind( array $reward ): string {
        if ( 'percentage_discount' === ( $reward['type'] ?? '' ) ) { return 'percentage';
        }
        if ( 'free_addon' === ( $reward['type'] ?? '' ) ) { return 'free';
        }
        return 'amount';
    }

    /** Pure configuration validity. The native catalogue is never modified. */
    public static function valid( array $reward ): bool {
        if ( self::ID !== (string) ( $reward['id'] ?? '' ) ||
            ! empty( $reward['claimable'] ) || (int) ( $reward['valid_days'] ?? 0 ) < 1 ) { return false;
        }
        $type = (string) ( $reward['type'] ?? '' );
        if ( 'fixed_discount' === $type ) { return (float) ( $reward['value'] ?? 0 ) > 0;
        }
        if ( 'percentage_discount' === $type ) {
            return (float) ( $reward['percent'] ?? 0 ) > 0 &&
                (float) ( $reward['percent'] ?? 0 ) <= 100 &&
                (float) ( $reward['max_discount'] ?? 0 ) > 0;
        }
        if ( 'free_addon' === $type ) {
            return RewardsService::variation_ok( (int) ( $reward['variation_id'] ?? 0 ) );
        }
        return false;
    }

    /**
     * Validate the exact reward terms against the same native voucher types
     * used by the unified Offers editor. Bonus points are a separate ledger
     * entitlement and deliberately not misrepresented as a voucher.
     */
    public static function from_post( array $post ) {
        $kind = sanitize_key( (string) ( $post['winback_kind'] ?? 'amount' ) );
        if ( ! in_array( $kind, array( 'amount', 'percentage', 'free' ), true ) ) {
            return new \WP_Error( 'growth_invalid', 'Choose a supported Win-Back voucher type.' );
        }
        $valid_days = absint( $post['winback_validity'] ?? 0 );
        if ( $valid_days < 1 || $valid_days > 3650 ) {
            return new \WP_Error( 'growth_invalid', 'Choose a voucher validity between 1 and 3650 days.' );
        }
        $include = RewardEligibility::ids( $post['winback_redeem_include'] ?? array() );
        $exclude = RewardEligibility::ids( $post['winback_redeem_exclude'] ?? array() );
        foreach ( array_merge( $include, $exclude ) as $variation_id ) {
            if ( ! RewardsService::variation_ok( $variation_id ) ) {
                return new \WP_Error( 'growth_invalid', 'Choose existing one-time services for voucher eligibility.' );
            }
        }
        if ( array_intersect( $include, $exclude ) ) {
            return new \WP_Error( 'growth_invalid', 'The same service cannot be both included and excluded.' );
        }
        $reward = array(
            'id' => self::ID, 'label' => 'Welcome Back · Return Reward',
            'description' => 'Time-limited reward for returning customers',
            'cost' => 0, 'claimable' => false, 'active' => false,
            'valid_days' => $valid_days,
            'eligible_variations' => $include,
            'excluded_variations' => $exclude,
        );
        if ( 'amount' === $kind ) {
            $value = $post['winback_amount'] ?? null;
            if ( ! is_scalar( $value ) || ! is_numeric( (string) $value ) ||
                (float) $value <= 0 || (float) $value > 1000000 ) {
                return new \WP_Error( 'growth_invalid', 'Enter a positive fixed reward amount.' );
            }
            $reward['type'] = 'fixed_discount';
            $reward['value'] = (float) $value;
        } elseif ( 'percentage' === $kind ) {
            $percent = $post['winback_percent'] ?? null;
            $cap = $post['winback_max_discount'] ?? null;
            if ( ! is_scalar( $percent ) || ! is_scalar( $cap ) ||
                ! is_numeric( (string) $percent ) || ! is_numeric( (string) $cap ) ||
                (float) $percent <= 0 || (float) $percent > 100 ||
                (float) $cap <= 0 || (float) $cap > 1000000 ) {
                return new \WP_Error( 'growth_invalid', 'Enter a valid percentage and positive maximum discount.' );
            }
            $reward['type'] = 'percentage_discount';
            $reward['percent'] = (float) $percent;
            $reward['max_discount'] = (float) $cap;
        } else {
            $variation_id = absint( $post['winback_free_variation'] ?? 0 );
            if ( $variation_id < 1 || ! RewardsService::variation_ok( $variation_id ) ) {
                return new \WP_Error( 'growth_invalid', 'Select an existing one-time service.' );
            }
            if ( $include && ! in_array( $variation_id, $include, true ) ||
                in_array( $variation_id, $exclude, true ) ) {
                return new \WP_Error( 'growth_invalid', 'The free service must be eligible for voucher use.' );
            }
            $reward['type'] = 'free_addon';
            $reward['variation_id'] = $variation_id;
        }
        return $reward;
    }
}
