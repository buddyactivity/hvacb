<?php
namespace HVACB\Admin;

use HVACB\Growth\RewardsService;
use HVACB\Loyalty\UnifiedRuleStore;
use HVACB\Loyalty\RewardEligibility;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** The owner-facing Create / Edit / Duplicate / Enable / Delete lifecycle. */
final class LoyaltyOfferLifecycle {
    private static function reward_by_id( array $cfg, string $id ): ?array {
        foreach ( (array) ( $cfg['rewards'] ?? array() ) as $reward ) {
            if ( (string) ( $reward['id'] ?? '' ) === $id ) { return $reward;
            }
        }
        return null;
    }

    public static function reward( array $cfg, array $rule ): ?array {
        return 'reward' === $rule['kind'] ? self::reward_by_id( $cfg, (string) $rule['reward'] ) : null;
    }

    /** Values for the same form used for both new and existing offers. */
    public static function editor_values( array $rule, array $cfg ): array {
        $reward = self::reward( $cfg, $rule );
        $type = 'points' === $rule['kind'] ? 'points' :
            ( 'free_addon' === ( $reward['type'] ?? '' ) ? 'free' :
            ( 'percentage_discount' === ( $reward['type'] ?? '' ) ? 'percentage' : 'amount' ) );
        return array(
            'title' => $rule['name'],
            'description' => (string) ( $reward['description'] ?? '' ),
            'kind' => $type, 'trigger' => $rule['trigger'],
            'amount' => (float) ( $reward['value'] ?? 0 ),
            'percent' => (float) ( $reward['percent'] ?? 0 ),
            'max_discount' => (float) ( $reward['max_discount'] ?? 0 ),
            'points' => (int) $rule['points'],
            'free_variation' => (int) ( $reward['variation_id'] ?? 0 ),
            'tier_group' => (string) ( $rule['tier_group'] ?? '' ),
            'min_amount' => (float) $rule['min_paid_minor'] / ( 10 ** Currency::decimals() ),
            'visit' => (int) $rule['visit'], 'every' => (int) $rule['every'],
            'include' => (array) $rule['include'], 'exclude' => (array) $rule['exclude'],
            'redeem_include' => (array) ( $reward['eligible_variations'] ?? array() ),
            'redeem_exclude' => (array) ( $reward['excluded_variations'] ?? array() ),
            'delivery' => (string) $rule['delivery'],
            'scratch_days' => (int) $rule['scratch_days'],
            'max_per_customer' => (int) $rule['max_per_customer'],
            'valid_days' => (int) ( $reward['valid_days'] ?? 90 ),
            'activate_now' => ! empty( $rule['active'] ),
        );
    }

    /** The rule, never the catalogue flag, decides if a rule-earned gift is available. */
    public static function sync_catalogue( array $cfg ): array {
        $referenced = array();
        $active = array();
        foreach ( UnifiedRuleStore::all() as $rule ) {
            if ( 'reward' !== $rule['kind'] ) { continue;
            }
            $key = (string) $rule['reward'];
            $referenced[$key] = true;
            if ( $rule['active'] && empty( $rule['archived'] ) ) { $active[$key] = true;
            }
        }
        foreach ( $cfg['rewards'] as &$reward ) {
            $key = (string) ( $reward['id'] ?? '' );
            if ( isset( $referenced[$key] ) ) {
                $reward['active'] = ! empty( $active[$key] );
                $reward['claimable'] = false;
            }
        }
        unset( $reward );
        return $cfg;
    }

    private static function conflicts_with_first_booking( array $candidate, string $except = '' ): bool {
        if ( empty( $candidate['active'] ) || 'first_booking' !== ( $candidate['trigger'] ?? '' ) ) { return false;
        }
        foreach ( UnifiedRuleStore::all() as $rule ) {
            if ( $rule['id'] === $except || ! $rule['active'] || ! empty( $rule['archived'] ) ) { continue;
            }
            if ( 'first_booking' === $rule['trigger'] ) { return true;
            }
        }
        return false;
    }

    private static function validate_variations( array $ids ): bool {
        $available = array_map( 'intval', array_keys( RewardCatalogueEditor::services() ) );
        return ! array_diff( RewardEligibility::ids( $ids ), $available );
    }

    private static function compile( array $input, array $cfg, ?array $old = null ) {
        $type = sanitize_key( (string) ( $input['kind'] ?? '' ) );
        $trigger = sanitize_key( (string) ( $input['trigger'] ?? '' ) );
        if ( ! in_array( $type, array( 'points', 'amount', 'percentage', 'free' ), true ) ||
            ! in_array( $trigger, array( 'booking', 'spend', 'visit', 'service_visits', 'first_booking' ), true ) ) {
            return new \WP_Error( 'invalid_offer', 'Choose a valid benefit and qualifying event.' );
        }
        $name = sanitize_text_field( (string) ( $input['title'] ?? '' ) );
        if ( '' === $name ) { return new \WP_Error( 'invalid_offer', 'Enter a reward name.' );
        }
        $include = RewardEligibility::ids( $input['include'] ?? array() );
        $exclude = RewardEligibility::ids( $input['exclude'] ?? array() );
        $redeem_include = RewardEligibility::ids( $input['redeem_include'] ?? array() );
        $redeem_exclude = RewardEligibility::ids( $input['redeem_exclude'] ?? array() );
        // Customer receives same-order gifts instantly, not a future voucher.
        if ( 'first_booking' === $trigger || 'points' === $type ) {
            $redeem_include = array();
            $redeem_exclude = array();
        }
        foreach ( array( $include, $exclude, $redeem_include, $redeem_exclude ) as $ids ) {
            if ( ! self::validate_variations( $ids ) ) { return new \WP_Error( 'invalid_service', 'Select existing services.' );
            }
        }
        if ( 'service_visits' === $trigger && ! $include ) {
            return new \WP_Error( 'invalid_service', 'Select at least one service for the repeat-visit condition.' );
        }
        $min = (float) ( $input['min_amount'] ?? 0 );
        if ( ( 'spend' === $trigger || 'first_booking' === $trigger ) && $min <= 0 ) {
            return new \WP_Error( 'invalid_amount', 'Set a positive qualifying booking amount.' );
        }
        if ( 'first_booking' === $trigger && 'free' !== $type ) {
            return new \WP_Error( 'invalid_offer', 'A same-order first-booking offer must provide a free service.' );
        }
        $points = absint( $input['points'] ?? 0 );
        $amount = (float) ( $input['amount'] ?? 0 );
        $percent = (float) ( $input['percent'] ?? 0 );
        $cap = (float) ( $input['max_discount'] ?? 0 );
        $variation = absint( $input['free_variation'] ?? 0 );
        if ( ( 'points' === $type && ( $points < 1 || $points > 100000 ) ) ||
            ( 'amount' === $type && ( $amount <= 0 || $amount > 1000000 ) ) ||
            ( 'percentage' === $type && ( $percent <= 0 || $percent > 100 || $cap <= 0 ) ) ||
            ( 'free' === $type && ( ! RewardsService::variation_ok( $variation ) ||
                ! self::validate_variations( array( $variation ) ) ) ) ) {
            return new \WP_Error( 'invalid_offer', 'Check the reward amount, discount cap, or selected service.' );
        }
        $active = ! empty( $input['activate_now'] );
        $existing_reward = $old ? self::reward_by_id( $cfg, (string) $old['reward'] ) : null;
        $reward_id = 'points' === $type ? '' :
            ( $existing_reward ? (string) $existing_reward['id'] : 'rw_' . bin2hex( random_bytes( 6 ) ) );
        $reward = null;
        if ( $reward_id ) {
            $reward = array(
                'id' => $reward_id, 'label' => $name,
                'description' => sanitize_text_field( (string) ( $input['description'] ?? '' ) ),
                'active' => $active, 'claimable' => false,
                // In-order gifts are fulfilled immediately; there is no issued
                // voucher to expire, so never invent 90-day validity for them.
                'valid_days' => 'first_booking' === $trigger ? 0 : min( 3650, absint( $input['valid_days'] ?? 90 ) ),
                'eligible_variations' => $redeem_include,
                'excluded_variations' => $redeem_exclude,
                'cost' => 0, 'type' => 'fixed_discount',
            );
            if ( 'amount' === $type ) {
                $reward['value'] = $amount;
            } elseif ( 'percentage' === $type ) {
                $reward['type'] = 'percentage_discount';
                $reward['percent'] = $percent;
                $reward['max_discount'] = $cap;
            } else {
                $reward['type'] = 'free_addon';
                $reward['variation_id'] = $variation;
            }
        }
        $rule = array(
            'name' => $name, 'active' => $active,
            'kind' => 'points' === $type ? 'points' : 'reward',
            'reward' => $reward_id, 'points' => $points,
            'trigger' => $trigger,
            'tier_group' => 'spend' === $trigger ? sanitize_key( (string) ( $input['tier_group'] ?? '' ) ) : '',
            'delivery' => 'points' !== $type && 'scratch' === ( $input['delivery'] ?? '' ) ? 'scratch' : 'automatic',
            'scratch_days' => absint( $input['scratch_days'] ?? 30 ),
            'min_paid_minor' => (int) round( max( 0, $min ) * ( 10 ** Currency::decimals() ) ),
            'visit' => absint( $input['visit'] ?? 1 ),
            'every' => absint( $input['every'] ?? 0 ),
            'include' => $include, 'exclude' => $exclude,
            'max_per_customer' => 'first_booking' === $trigger ? 1 : absint( $input['max_per_customer'] ?? ( in_array( $trigger, array( 'booking', 'spend' ), true ) ? 0 : 1 ) ),
        );
        if ( $old ) {
            $rule['id'] = $old['id'];
            $rule['version'] = $old['version'] + 1;
            $rule['effective_at'] = current_time( 'mysql', true );
        } else {
            $rule['id'] = 'ur_0123456789abcdef';
            $rule['version'] = 1;
            $rule['effective_at'] = current_time( 'mysql', true );
        }
        if ( ! UnifiedRuleStore::clean( $rule ) ) { return new \WP_Error( 'invalid_rule', 'Invalid reward conditions.' );
        }
        if ( self::conflicts_with_first_booking( $rule, $old['id'] ?? '' ) ) {
            return new \WP_Error( 'duplicate_first_booking', 'Only one first-booking gift can be enabled at a time.' );
        }
        return array( 'rule' => $rule, 'reward' => $reward );
    }

    public static function create( array $input, array $cfg ) {
        $compiled = self::compile( $input, $cfg );
        if ( is_wp_error( $compiled ) ) { return $compiled;
        }
        $rule = $compiled['rule'];
        $new = UnifiedRuleStore::add( $rule );
        if ( is_wp_error( $new ) ) { return $new;
        }
        if ( $compiled['reward'] ) {
            $cfg['rewards'][] = $compiled['reward'];
            RewardsService::save_configuration( self::sync_catalogue( $cfg ) );
        }
        return 'offer_created';
    }

    public static function process( string $action, array $input, array $cfg ) {
        $id = sanitize_key( (string) ( $input['rule_id'] ?? '' ) );
        $old = UnifiedRuleStore::find( $id );
        $expected = absint( $input['rule_version'] ?? 0 );
        if ( ! $old || $expected !== (int) $old['version'] ) {
            return new \WP_Error( 'stale_rule', 'Offer has changed. Reload the Offers page before retrying.' );
        }
        if ( 'toggle_rule' === $action ) {
            if ( ! empty( $input['rule_enabled'] ) ) {
                if ( self::conflicts_with_first_booking( $old, $id ) ) {
                    return new \WP_Error( 'duplicate_first_booking', 'Another first-booking gift is already active.' );
                }
                if ( 'reward' === $old['kind'] ) {
                    $reward = self::reward_by_id( $cfg, (string) $old['reward'] );
                    if ( ! $reward ) { return new \WP_Error( 'missing_reward', 'The reward definition no longer exists.' );
                    }
                    if ( 'free_addon' === $reward['type'] && ! RewardsService::variation_ok( (int) $reward['variation_id'] ) ) {
                        return new \WP_Error( 'invalid_service', 'The selected free service is no longer available.' );
                    }
                }
            }
            if ( ! UnifiedRuleStore::set_active( $id, ! empty( $input['rule_enabled'] ) ) ) {
                return new \WP_Error( 'cannot_toggle', 'This offer cannot be enabled.' );
            }
            RewardsService::save_configuration( self::sync_catalogue( $cfg ) );
            return 'rule_updated';
        }
        if ( 'delete_offer' === $action ) {
            if ( empty( $input['confirm_delete'] ) ) { return new \WP_Error( 'confirm_delete', 'Confirm deletion first.' );
            }
            $result = UnifiedRuleStore::remove( $id, $expected );
            if ( is_wp_error( $result ) ) { return $result;
            }
            $cfg = self::sync_catalogue( $cfg );
            // A deleted unissued offer owns its dedicated reward definition.
            if ( 'deleted' === $result && 'reward' === $old['kind'] ) {
                $still_used = false;
                foreach ( UnifiedRuleStore::all() as $remaining ) {
                    if ( 'reward' === $remaining['kind'] && $remaining['reward'] === $old['reward'] ) { $still_used = true;
                    }
                }
                if ( ! $still_used ) {
                    $cfg['rewards'] = array_values( array_filter( $cfg['rewards'], static function ( $reward ) use ( $old ) {
                        return (string) ( $reward['id'] ?? '' ) !== (string) $old['reward'];
                    } ) );
                }
            }
            if ( 'archived' === $result ) {
                foreach ( $cfg['rewards'] as &$reward ) {
                    if ( 'reward' === $old['kind'] && (string) $reward['id'] === $old['reward'] ) {
                        $reward['active'] = false;
                        $reward['claimable'] = false;
                    }
                }
                unset( $reward );
            }
            RewardsService::save_configuration( $cfg );
            return 'deleted' === $result ? 'offer_deleted' : 'offer_archived';
        }
        if ( 'duplicate_offer' === $action ) {
            if ( ! empty( $old['archived'] ) ) { return new \WP_Error( 'archived_rule', 'Cannot copy an archived offer.' );
            }
            $copy = $old;
            $copy['name'] .= ' (Copy)';
            $copy['active'] = false;
            $copy['version'] = 1;
            $new_reward = null;
            if ( 'reward' === $old['kind'] ) {
                $source = self::reward_by_id( $cfg, (string) $old['reward'] );
                if ( ! $source ) { return new \WP_Error( 'missing_reward', 'This offer has a missing reward definition.' );
                }
                $new_reward = $source;
                $new_reward['id'] = 'rw_' . bin2hex( random_bytes( 6 ) );
                $new_reward['label'] = $copy['name'];
                $new_reward['active'] = false;
                $new_reward['claimable'] = false;
                $copy['reward'] = $new_reward['id'];
                $cfg['rewards'][] = $new_reward;
            }
            $new = UnifiedRuleStore::add( $copy );
            if ( is_wp_error( $new ) ) { return $new;
            }
            RewardsService::save_configuration( $cfg );
            return 'offer_duplicated';
        }
        if ( 'edit_offer' === $action ) {
            if ( ! empty( $old['archived'] ) ) { return new \WP_Error( 'archived_rule', 'Archived offers are read-only.' );
            }
            if ( UnifiedRuleStore::has_history( $id ) ) {
                return new \WP_Error( 'historical_rule', 'This reward has issued benefits. Duplicate it, then retire the original to preserve customer terms.' );
            }
            $result = self::compile( $input, $cfg, $old );
            if ( is_wp_error( $result ) ) { return $result;
            }
            $saved = UnifiedRuleStore::replace( $id, $result['rule'], $expected );
            if ( is_wp_error( $saved ) ) { return $saved;
            }
            $next = $result['reward'];
            if ( $next ) {
                $matched = false;
                foreach ( $cfg['rewards'] as &$reward ) {
                    if ( (string) ( $reward['id'] ?? '' ) === (string) $next['id'] ) {
                        $reward = $next;
                        $matched = true;
                    }
                }
                unset( $reward );
                if ( ! $matched ) { $cfg['rewards'][] = $next;
                }
            }
            if ( $old['kind'] === 'reward' && ( ! $next || $old['reward'] !== $next['id'] ) ) {
                $cfg['rewards'] = array_values( array_filter( $cfg['rewards'], static function ( $reward ) use ( $old ) {
                    return (string) ( $reward['id'] ?? '' ) !== (string) $old['reward'];
                } ) );
            }
            RewardsService::save_configuration( self::sync_catalogue( $cfg ) );
            return 'offer_updated';
        }
        return new \WP_Error( 'unknown_action', 'Unsupported offer action.' );
    }
}
