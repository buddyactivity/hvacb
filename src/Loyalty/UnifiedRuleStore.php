<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Versioned, opt-in rules stored separately from historic programme settings.
 * Reading these never migrates, resets or issues anything.
 */
final class UnifiedRuleStore {
    public const OPTION = 'hvacb_unified_reward_rules_v1';
    public const MAX_RULES = 80;

    public static function all(): array {
        $raw = get_option( self::OPTION, array() );
        if ( ! is_array( $raw ) ) { return array();
        }
        $out = array();
        foreach ( $raw as $r ) {
            $clean = self::clean( $r );
            if ( $clean ) { $out[] = $clean;
            }
        }
        return $out;
    }

    public static function clean( $raw ): ?array {
        if ( ! is_array( $raw ) ) { return null;
        }
        $id = sanitize_key( (string) ( $raw['id'] ?? '' ) );
        if ( ! preg_match( '/^ur_[a-z0-9]{10,32}$/', $id ) ) { return null;
        }
        $kind = sanitize_key( (string) ( $raw['kind'] ?? '' ) );
        if ( ! in_array( $kind, array( 'points', 'reward' ), true ) ) { return null;
        }
        $trigger = sanitize_key( (string) ( $raw['trigger'] ?? '' ) );
        if ( ! in_array( $trigger, array( 'booking', 'spend', 'visit', 'service_visits', 'first_booking' ), true ) ) { return null;
        }
        $value = absint( $raw['points'] ?? 0 );
        $reward = sanitize_key( (string) ( $raw['reward'] ?? '' ) );
        if ( ( 'points' === $kind && $value < 1 ) || ( 'reward' === $kind && ! $reward ) ) { return null;
        }
        if ( 'first_booking' === $trigger && 'reward' !== $kind ) { return null;
        }
        $include = RewardEligibility::ids( $raw['include'] ?? array() );
        $exclude = RewardEligibility::ids( $raw['exclude'] ?? array() );
        if ( 'service_visits' === $trigger && ! $include ) { return null;
        }
        $start = (string) ( $raw['effective_at'] ?? '' );
        if ( ! preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $start ) ) { return null;
        }
        return array(
            'id' => $id,
            'name' => sanitize_text_field( (string) ( $raw['name'] ?? 'Customer reward' ) ),
            'active' => ! empty( $raw['active'] ),
            'archived' => ! empty( $raw['archived'] ),
            'kind' => $kind,
            'reward' => $reward,
            'points' => $value,
            'trigger' => $trigger,
            'tier_group' => sanitize_key( (string) ( $raw['tier_group'] ?? '' ) ),
            'delivery' => 'first_booking' === $trigger ? 'in_order' : ( 'scratch' === ( $raw['delivery'] ?? '' ) ? 'scratch' : 'automatic' ),
            'scratch_days' => max( 1, min( 365, absint( $raw['scratch_days'] ?? 30 ) ) ),
            'min_paid_minor' => max( 0, (int) ( $raw['min_paid_minor'] ?? 0 ) ),
            'visit' => max( 1, min( 1000, absint( $raw['visit'] ?? 1 ) ) ),
            'every' => max( 0, min( 1000, absint( $raw['every'] ?? 0 ) ) ),
            'include' => $include,
            'exclude' => $exclude,
            'max_per_customer' => max( 0, min( 500, absint( $raw['max_per_customer'] ?? 0 ) ) ),
            'effective_at' => $start,
            'version' => max( 1, absint( $raw['version'] ?? 1 ) ),
        );
    }

    public static function add( array $input ) {
        $list = self::all();
        if ( count( $list ) >= self::MAX_RULES ) {
            return new \WP_Error( 'rule_limit', 'The reward rule limit has been reached.' );
        }
        $input['id'] = 'ur_' . bin2hex( random_bytes( 8 ) );
        $input['effective_at'] = current_time( 'mysql', true );
        $input['version'] = 1;
        $rule = self::clean( $input );
        if ( ! $rule ) { return new \WP_Error( 'invalid_rule', 'Complete the reward and qualifying conditions.' );
        }
        $list[] = $rule;
        update_option( self::OPTION, $list, false );
        return $rule;
    }

    /** Disabling preserves the ID and issuance history, never deletes past benefits. */
    public static function find( string $id ): ?array {
        foreach ( self::all() as $rule ) {
            if ( $rule['id'] === $id ) { return $rule;
            }
        }
        return null;
    }

    /**
     * Edit an existing offer without changing its immutable identity.
     * Future awards use the new terms; issued vouchers retain their own snapshots.
     * Optimistic revision prevents stale editor tabs overwriting recent changes.
     */
    public static function replace( string $id, array $changes, int $expected_version ) {
        $all = self::all();
        foreach ( $all as $i => $old ) {
            if ( $old['id'] !== $id ) { continue;
            }
            if ( ! empty( $old['archived'] ) ) { return new \WP_Error( 'archived_rule', 'Archived offers cannot be edited.' );
            }
            if ( $expected_version !== $old['version'] ) { return new \WP_Error( 'stale_rule', 'This offer changed in another tab. Reload before saving.' );
            }
            $changes['id'] = $old['id'];
            $changes['version'] = $old['version'] + 1;
            // A new rule revision must not issue rewards against older bookings.
            $changes['effective_at'] = current_time( 'mysql', true );
            $changes['archived'] = false;
            $new = self::clean( $changes );
            if ( ! $new ) { return new \WP_Error( 'invalid_rule', 'Check the reward conditions.' );
            }
            $all[$i] = $new;
            update_option( self::OPTION, array_values( $all ), false );
            return $new;
        }
        return new \WP_Error( 'missing_rule', 'That offer no longer exists.' );
    }

    /** Issued points and vouchers need an audit history. */
    public static function has_history( string $id ): bool {
        global $wpdb;
        $events = $wpdb->prefix . 'hvacb_growth_events';
        $cards = $wpdb->prefix . 'hvacb_scratch_cards';
        $count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE rule_id=%s", $id ) );
        if ( $count > 0 ) { return true;
        }
        $count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cards} WHERE campaign_id=%s", $id ) );
        if ( $count > 0 ) { return true;
        }
        $rule = self::find( $id );
        if ( $rule && 'first_booking' === $rule['trigger'] ) {
            $variation = 0;
            foreach ( (array) \HVACB\Growth\RewardsService::configuration()['rewards'] as $reward ) {
                if ( (string) ( $reward['id'] ?? '' ) === $rule['reward'] ) {
                    $variation = (int) ( $reward['variation_id'] ?? 0 );
                }
            }
            if ( $variation > 0 ) {
                $items = $wpdb->prefix . 'hvacb_booking_items';
                $bookings = $wpdb->prefix . 'hvacb_bookings';
                $used = $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$items} i INNER JOIN {$bookings} b ON b.id=i.booking_id
                     WHERE i.variant_id=%d AND i.unit_minor=0 AND b.is_test=0
                       AND i.product_name LIKE %s AND i.created_at >= %s",
                    $variation, '%(Free first-booking offer)%', $rule['effective_at']
                ) );
                if ( null === $used || (int) $used > 0 ) { return true;
                }
            }
        }
        return false;
    }

    /**
     * Delete an unissued offer; otherwise retire it and keep the audit record.
     * The caller separately removes an orphaned reward catalogue row only on hard delete.
     */
    public static function remove( string $id, int $expected_version ) {
        $all = self::all();
        foreach ( $all as $index => $rule ) {
            if ( $rule['id'] !== $id ) { continue;
            }
            if ( $expected_version !== $rule['version'] ) { return new \WP_Error( 'stale_rule', 'Reload this offer before deleting.' );
            }
            if ( self::has_history( $id ) ) {
                $all[$index]['active'] = false;
                $all[$index]['archived'] = true;
                $all[$index]['version']++;
                update_option( self::OPTION, $all, false );
                return 'archived';
            }
            unset( $all[$index] );
            update_option( self::OPTION, array_values( $all ), false );
            return 'deleted';
        }
        return new \WP_Error( 'missing_rule', 'That offer no longer exists.' );
    }

    public static function set_active( string $id, bool $active ): bool {
        $list = self::all();
        foreach ( $list as &$rule ) {
            if ( $id !== $rule['id'] ) { continue;
            }
            if ( $active && ! empty( $rule['archived'] ) ) { return false;
            }
            $rule['active'] = $active;
            $rule['version']++;
            // Enabling previously disabled rules starts forward, never retroactively.
            if ( $active ) { $rule['effective_at'] = current_time( 'mysql', true );
            }
            update_option( self::OPTION, $list, false );
            return true;
        }
        return false;
    }
}
