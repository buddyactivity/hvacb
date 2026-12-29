<?php
namespace HVACB\Growth;

use HVACB\Core\TerminologyRegistry;
use HVACB\Core\BusinessContext;
use HVACB\Core\BusinessConfiguration;
use HVACB\Core\RegionProfile;

defined( 'ABSPATH' ) || exit;

/**
 * Central rewards configuration used by earning, display and portal surfaces.
 * Rewards are opt-in at the business level, and gated by the "loyalty"
 * feature switch in the business configuration; both must be on.
 *
 * Every reward has a permanent id. Renaming a reward never changes it, so milestones and
 * issued rewards keep pointing at the right thing.
 */
final class RewardsService {
    const OPTION = 'hvacb_rewards_settings';
    const DEFAULT_BOOKING_POINTS = 10;
    const REDEMPTION_AUTOMATIC = 'automatic';
    const REDEMPTION_AT_BUSINESS = 'at_business';

    /** Earning events that really pay out today. Others (referral, birthday, anniversary) arrive in later phases. */
    const SUPPORTED_EVENTS = array( 'account_created', 'profile_completed', 'review_feedback' );

    // Balance-redemption channel: where a customer may spend a percentage of
    // their points balance as a money discount on a booking.
    const REDEEM_CHANNEL_ONLINE      = 'online';
    const REDEEM_CHANNEL_AT_BUSINESS = 'at_business';
    const REDEEM_CHANNEL_BOTH        = 'both';

    // Starting values, written for India (rupees). Use the default_*() methods
    // below, which scale the money-valued ones to the owner's country. An
    // owner-saved value is never scaled.
    const DEFAULT_REDEEM_POINT_VALUE       = 1.0;  // money per 1 point
    const DEFAULT_REDEEM_PERCENTAGE        = 50;   // % of the booking value points may pay for
    const DEFAULT_REDEEM_MIN_BALANCE       = 50;   // balance required to unlock
    const DEFAULT_REDEEM_MIN_BOOKING       = 0;    // minimum booking subtotal
    const DEFAULT_REDEEM_MAX_DISCOUNT      = 0;    // cap per booking (0 = none)

    /** Money per point, for the owner's country (India: 1.0). */
    public static function default_point_value(): float {
        return RegionProfile::scale_money( self::DEFAULT_REDEEM_POINT_VALUE, 0.001 );
    }

    /** Balance needed to unlock redemption, for the owner's country (India: 50). */
    public static function default_min_balance(): float {
        return RegionProfile::scale_money( self::DEFAULT_REDEEM_MIN_BALANCE );
    }

    public static function default_min_booking(): float {
        return RegionProfile::scale_money( self::DEFAULT_REDEEM_MIN_BOOKING );
    }

    public static function default_max_discount(): float {
        return RegionProfile::scale_money( self::DEFAULT_REDEEM_MAX_DISCOUNT );
    }

    public static function enabled() {
        if ( class_exists( BusinessConfiguration::class ) && ! BusinessConfiguration::enabled( 'loyalty' ) ) { return false;
        }
        $settings = get_option( self::OPTION, array() );
        return is_array( $settings ) && ! empty( $settings['enabled'] );
    }

    public static function industry() {
        return BusinessContext::type();
    }

    /** Whether a FluentCart variation exists and is a one-time service a reward can give. */
    public static function variation_ok( $variation_id ) {
        $id = absint( $variation_id );
        if ( $id < 1 ) { return false;
        }
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) { return true;
        }
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}fct_product_variations WHERE id = %d AND payment_type = 'onetime'", $id ) );
    }

    /** Every reward gets a permanent id (an older reward keeps the slug of its label), an active flag and a description. */
    private static function with_ids( array $rewards ) {
        $out  = array();
        $seen = array();
        foreach ( $rewards as $r ) {
            if ( ! is_array( $r ) ) { continue;
            }
            $id = sanitize_key( (string) ( $r['id'] ?? '' ) );
            if ( '' === $id ) { $id = sanitize_title( (string) ( $r['label'] ?? '' ) );
            }
            if ( '' === $id ) { continue;
            }
            while ( isset( $seen[ $id ] ) ) { $id .= 'x';
            }
            $seen[ $id ] = true;
            $r['id']          = $id;
            $r['active']      = ! isset( $r['active'] ) || ! empty( $r['active'] );
            $r['description'] = (string) ( $r['description'] ?? '' );
            $out[] = $r;
        }
        return $out;
    }

    public static function configuration() {
        $settings = get_option( self::OPTION, array() );
        $settings = is_array( $settings ) ? $settings : array();
        $industry = sanitize_key( self::industry() );
        $template = sanitize_key( $settings['template'] ?? 'simple' );
        $preset   = LoyaltyProgramCatalog::get_template( $template, $industry );

        $booking_points = isset( $settings['booking_points'] ) ? absint( $settings['booking_points'] ) : absint( $preset['booking_points'] );
        if ( $booking_points < 1 ) { $booking_points = self::DEFAULT_BOOKING_POINTS;
        }

        $milestones = isset( $settings['milestones'] ) && is_array( $settings['milestones'] ) ? $settings['milestones'] : array();
        $rewards    = isset( $settings['rewards'] ) && is_array( $settings['rewards'] ) ? $settings['rewards'] : array();
        $rewards    = self::with_ids( $rewards );
        $earning_events = isset( $settings['earning_events'] ) && is_array( $settings['earning_events'] ) ? self::sanitize_earning_events( $settings['earning_events'] ) : array();

        $redemption_mode = sanitize_key( $settings['redemption_mode'] ?? self::REDEMPTION_AUTOMATIC );
        if ( ! in_array( $redemption_mode, array( self::REDEMPTION_AUTOMATIC, self::REDEMPTION_AT_BUSINESS ), true ) ) {
            $redemption_mode = self::REDEMPTION_AUTOMATIC;
        }

        $earning_mode = sanitize_key( $settings['earning_mode'] ?? 'percentage' );
        if ( ! in_array( $earning_mode, array( 'fixed', 'percentage' ), true ) ) { $earning_mode = 'fixed';
        }
        $earning_percentage = isset( $settings['earning_percentage'] ) ? max( 0, min( 100, (float) $settings['earning_percentage'] ) ) : 0.0;

        // --- Balance redemption at checkout (all opt-in; off by default) ----
        $redeem_channel = sanitize_key( $settings['redeem_channel'] ?? self::REDEEM_CHANNEL_ONLINE );
        if ( ! in_array( $redeem_channel, array( self::REDEEM_CHANNEL_ONLINE, self::REDEEM_CHANNEL_AT_BUSINESS, self::REDEEM_CHANNEL_BOTH ), true ) ) {
            $redeem_channel = self::REDEEM_CHANNEL_ONLINE;
        }
        $redeem_point_value = isset( $settings['redeem_point_value'] ) ? (float) $settings['redeem_point_value'] : self::default_point_value();
        if ( $redeem_point_value <= 0 ) { $redeem_point_value = self::default_point_value();
        }
        $earn_trigger = sanitize_key( $settings['earn_trigger'] ?? 'completed_and_paid' );
        if ( ! in_array( $earn_trigger, array( 'paid', 'completed_and_paid' ), true ) ) { $earn_trigger = 'completed_and_paid';
        }
        $expiry_days = isset( $settings['points_expiry_days'] ) ? max( 0, min( 3650, absint( $settings['points_expiry_days'] ) ) ) : 0;
        $warn_days = isset( $settings['expiry_warning_days'] ) ? max( 0, min( 90, absint( $settings['expiry_warning_days'] ) ) ) : 14;
        $redeem_percentage = isset( $settings['redeem_percentage'] ) ? (int) max( 0, min( 100, (int) $settings['redeem_percentage'] ) ) : self::DEFAULT_REDEEM_PERCENTAGE;

        return array(
            'enabled'            => ! empty( $settings['enabled'] ),
            'industry'           => $industry,
            'template'           => $template,
            'booking_points'     => $booking_points,
            'earning_mode'       => $earning_mode,
            'earning_percentage' => $earning_percentage,
            'earning_events'     => $earning_events,
            'earning_variations' => \HVACB\Loyalty\RewardEligibility::ids( $settings['earning_variations'] ?? array() ),
            'redemption_variations' => \HVACB\Loyalty\RewardEligibility::ids( $settings['redemption_variations'] ?? array() ),
            'voucher_stack_policy' => 'single' === ( $settings['voucher_stack_policy'] ?? 'single' ) ? 'single' : 'legacy',
            'reward_mix'         => 'combine' === ( $settings['reward_mix'] ?? 'one' ) ? 'combine' : 'one',
            'milestones'         => $milestones,
            'rewards'            => $rewards,
            'redemption_mode'    => $redemption_mode,
            'redemption_approval'=> ! empty( $settings['redemption_approval'] ),
            // Balance redemption
            'balance_redeem_enabled'    => ! empty( $settings['balance_redeem_enabled'] ),
            'redeem_point_value'        => $redeem_point_value,
            'redeem_percentage'         => $redeem_percentage,
            'redeem_min_balance'        => isset( $settings['redeem_min_balance'] ) ? max( 0, (float) $settings['redeem_min_balance'] ) : self::default_min_balance(),
            'redeem_min_booking_amount' => isset( $settings['redeem_min_booking_amount'] ) ? max( 0, (float) $settings['redeem_min_booking_amount'] ) : self::default_min_booking(),
            'redeem_max_discount'       => isset( $settings['redeem_max_discount'] ) ? max( 0, (float) $settings['redeem_max_discount'] ) : self::default_max_discount(),
            'redeem_channel'            => $redeem_channel,
            'redeem_require_otp'        => array_key_exists( 'redeem_require_otp', $settings ) ? ! empty( $settings['redeem_require_otp'] ) : true,
            'earn_trigger'              => $earn_trigger,
            'plan_purchase_points'      => ! empty( $settings['plan_purchase_points'] ),
            'points_expiry_days'        => $expiry_days,
            'expiry_warning_days'       => $warn_days,
        );
    }

    public static function apply_template( $template, $industry = '' ) {
        $industry = sanitize_key( self::industry() );
        $template = sanitize_key( $template ?: 'simple' );
        $preset = LoyaltyProgramCatalog::get_template( $template, $industry );

        return array(
            'enabled'             => false,
            'industry'            => $industry,
            'template'            => $template,
            'booking_points'      => max( 1, absint( $preset['booking_points'] ) ),
            'earning_mode'        => 'percentage',
            'earning_percentage'  => 0.0,
            'earning_events'      => array(),
            'milestones'          => array(),
            'rewards'             => array(),
            'redemption_mode'     => self::REDEMPTION_AUTOMATIC,
            'redemption_approval' => false,
            'reward_mix'          => 'one',
            // Balance redemption defaults (kept off; sensible starting values).
            'balance_redeem_enabled'    => false,
            'redeem_point_value'        => self::default_point_value(),
            'redeem_percentage'         => self::DEFAULT_REDEEM_PERCENTAGE,
            'redeem_min_balance'        => self::default_min_balance(),
            'redeem_min_booking_amount' => self::default_min_booking(),
            'redeem_max_discount'       => self::default_max_discount(),
            'redeem_channel'            => self::REDEEM_CHANNEL_ONLINE,
            'redeem_require_otp'        => true,
            'earn_trigger'              => 'completed_and_paid',
            'plan_purchase_points'      => false,
            'points_expiry_days'        => 0,
            'expiry_warning_days'       => 14,
        );
    }

    public static function save_configuration( array $input ) {
        $current  = self::configuration();
        $industry = sanitize_key( self::industry() );
        $template = sanitize_key( $input['template'] ?? $current['template'] );
        $preset   = LoyaltyProgramCatalog::get_template( $template, $industry );

        $points = isset( $input['booking_points'] ) ? absint( $input['booking_points'] ) : $current['booking_points'];
        if ( $points < 1 ) { $points = self::DEFAULT_BOOKING_POINTS;
        }

        $earning_mode = sanitize_key( $input['earning_mode'] ?? $current['earning_mode'] ?? 'fixed' );
        if ( ! in_array( $earning_mode, array( 'fixed', 'percentage' ), true ) ) { $earning_mode = 'fixed';
        }
        $earning_percentage = isset( $input['earning_percentage'] ) ? max( 0, min( 100, (float) $input['earning_percentage'] ) ) : (float) ( $current['earning_percentage'] ?? 0 );

        $earning_events = isset( $input['earning_events'] ) && is_array( $input['earning_events'] ) ? self::sanitize_earning_events( $input['earning_events'] ) : $current['earning_events'];
        // Industry presets never silently create bonus earning events.

        $milestones = isset( $input['milestones'] ) && is_array( $input['milestones'] ) ? self::sanitize_milestones( $input['milestones'] ) : $current['milestones'];
        // Milestones come only from explicitly saved owner reward rules.

        $rewards = isset( $input['rewards'] ) && is_array( $input['rewards'] ) ? self::sanitize_rewards( $input['rewards'] ) : $current['rewards'];
        // Rewards come only from explicitly saved owner reward rules.

        $redemption_mode = sanitize_key( $input['redemption_mode'] ?? $current['redemption_mode'] );
        if ( ! in_array( $redemption_mode, array( self::REDEMPTION_AUTOMATIC, self::REDEMPTION_AT_BUSINESS ), true ) ) {
            $redemption_mode = self::REDEMPTION_AUTOMATIC;
        }

        // --- Balance redemption -------------------------------------------
        $redeem_channel = sanitize_key( $input['redeem_channel'] ?? $current['redeem_channel'] );
        if ( ! in_array( $redeem_channel, array( self::REDEEM_CHANNEL_ONLINE, self::REDEEM_CHANNEL_AT_BUSINESS, self::REDEEM_CHANNEL_BOTH ), true ) ) {
            $redeem_channel = self::REDEEM_CHANNEL_ONLINE;
        }
        $redeem_point_value = isset( $input['redeem_point_value'] ) ? (float) $input['redeem_point_value'] : (float) $current['redeem_point_value'];
        if ( $redeem_point_value <= 0 ) { $redeem_point_value = self::default_point_value();
        }
        $redeem_percentage = isset( $input['redeem_percentage'] ) ? (int) max( 0, min( 100, (int) $input['redeem_percentage'] ) ) : (int) $current['redeem_percentage'];

        $saved = array(
            'enabled'             => ! empty( $input['enabled'] ),
            'industry'            => $industry,
            'template'            => $template,
            'booking_points'      => $points,
            'earning_mode'        => $earning_mode,
            'earning_percentage'  => $earning_percentage,
            'earning_events'      => $earning_events,
            'earning_variations' => array_key_exists( 'earning_variations', $input ) ? \HVACB\Loyalty\RewardEligibility::ids( $input['earning_variations'] ) : $current['earning_variations'],
            'redemption_variations' => array_key_exists( 'redemption_variations', $input ) ? \HVACB\Loyalty\RewardEligibility::ids( $input['redemption_variations'] ) : $current['redemption_variations'],
            'voucher_stack_policy' => 'single' === ( $input['voucher_stack_policy'] ?? $current['voucher_stack_policy'] ) ? 'single' : 'legacy',
            'reward_mix'          => 'combine' === ( $input['reward_mix'] ?? $current['reward_mix'] ) ? 'combine' : 'one',
            'milestones'          => $milestones,
            'rewards'             => $rewards,
            'redemption_mode'     => $redemption_mode,
            'redemption_approval' => $redemption_mode === self::REDEMPTION_AT_BUSINESS && ! empty( $input['redemption_approval'] ),
            // Balance redemption
            'balance_redeem_enabled'    => ! empty( $input['balance_redeem_enabled'] ),
            'redeem_point_value'        => $redeem_point_value,
            'redeem_percentage'         => $redeem_percentage,
            'redeem_min_balance'        => isset( $input['redeem_min_balance'] ) ? max( 0, (float) $input['redeem_min_balance'] ) : (float) $current['redeem_min_balance'],
            'redeem_min_booking_amount' => isset( $input['redeem_min_booking_amount'] ) ? max( 0, (float) $input['redeem_min_booking_amount'] ) : (float) $current['redeem_min_booking_amount'],
            'redeem_max_discount'       => isset( $input['redeem_max_discount'] ) ? max( 0, (float) $input['redeem_max_discount'] ) : (float) $current['redeem_max_discount'],
            'redeem_channel'            => $redeem_channel,
            'redeem_require_otp'        => ! empty( $input['redeem_require_otp'] ),
            'earn_trigger'              => in_array( sanitize_key( (string) ( $input['earn_trigger'] ?? '' ) ), array( 'paid', 'completed_and_paid' ), true ) ? sanitize_key( (string) $input['earn_trigger'] ) : $current['earn_trigger'],
            'plan_purchase_points'      => array_key_exists( 'plan_purchase_points', $input ) ? ! empty( $input['plan_purchase_points'] ) : ! empty( $current['plan_purchase_points'] ),
            'points_expiry_days'        => array_key_exists( 'points_expiry_days', $input ) ? max( 0, min( 3650, absint( $input['points_expiry_days'] ) ) ) : (int) $current['points_expiry_days'],
            'expiry_warning_days'       => array_key_exists( 'expiry_warning_days', $input ) ? max( 0, min( 90, absint( $input['expiry_warning_days'] ) ) ) : (int) $current['expiry_warning_days'],
        );

        update_option( self::OPTION, $saved, false );
        return self::configuration();
    }

    public static function earning_events() {
        if ( ! self::enabled() ) { return array();
        }
        return self::configuration()['earning_events'];
    }

    public static function earning_event_points( $key ) {
        $key = sanitize_key( $key );
        foreach ( self::earning_events() as $event ) {
            if ( $key === sanitize_key( $event['key'] ?? '' ) ) { return absint( $event['points'] ?? 0 );
            }
        }
        return 0;
    }

    /**
     * Points for a settled order. Percentage mode earns on the amount paid after
     * discounts and plan cover, excluding added tax; fixed mode earns a flat
     * number per paid booking. A zero-value order earns nothing in either mode.
     *
     * @param int $paid_minor Amount paid, minor units.
     * @param int $tax_minor  Tax inside that amount, minor units.
     */
    public static function points_for_order( $paid_minor, $tax_minor = 0 ) {
        if ( ! self::enabled() || (int) $paid_minor < 1 ) { return 0;
        }
        $settings = self::configuration();
        if ( 'percentage' === $settings['earning_mode'] ) {
            $points = \HVACB\Loyalty\PointsMath::earned_percent( $paid_minor, $tax_minor, $settings['earning_percentage'] );
        } else {
            $points = (int) $settings['booking_points'];
        }
        return max( 0, (int) apply_filters( 'hvacb_growth_booking_points', $points, (int) $paid_minor ) );
    }

    /**
     * Whether balance redemption (redeem points as a money discount on
     * a booking, up to a share of the booking value) is usable at all: rewards on, feature on, MyCred present.
     */
    public static function balance_redeem_enabled() {
        if ( ! self::enabled() ) { return false;
        }
        $cfg = self::configuration();
        return ! empty( $cfg['balance_redeem_enabled'] );
    }

    /**
     * Whether points may be spent here: online (the booking sheet), at the business (staff-assisted), or both.
     * The owner chooses this in the redemption settings.
     */
    public static function redeem_channel_allows( $staff_assisted ) {
        $channel = self::configuration()['redeem_channel'];
        if ( self::REDEEM_CHANNEL_BOTH === $channel ) { return true;
        }
        return $staff_assisted ? self::REDEEM_CHANNEL_AT_BUSINESS === $channel : self::REDEEM_CHANNEL_ONLINE === $channel;
    }

    /** Points for a visit wait until the service is marked completed (and the booking is paid). */
    public static function earn_on_completion() {
        return 'completed_and_paid' === self::configuration()['earn_trigger'];
    }

    /** Whether buying a plan or pack earns points. Off unless the owner allows it. */
    public static function plan_purchase_points() {
        return ! empty( self::configuration()['plan_purchase_points'] );
    }

    public static function milestones() {
        if ( ! self::enabled() ) { return array();
        }
        return self::configuration()['milestones'];
    }

    /** Rewards customers can be offered: active ones only. Archived rewards stay in settings so issued ones keep their meaning. */
    public static function rewards() {
        if ( ! self::enabled() ) { return array();
        }
        return array_values( array_filter( self::configuration()['rewards'], static function ( $r ) {
            return ! empty( $r['active'] );
        } ) );
    }


    private static function sanitize_earning_events( array $events ) {
        $clean = array();

        foreach ( $events as $event ) {
            if ( ! is_array( $event ) ) { continue;
            }
            $key = sanitize_key( $event['key'] ?? '' );
            $points = absint( $event['points'] ?? 0 );
            if ( ! in_array( $key, self::SUPPORTED_EVENTS, true ) || $points < 1 ) { continue;
            }
            $clean[] = array(
                'key' => $key,
                'label' => sanitize_text_field( $event['label'] ?? $key ),
                'points' => $points,
            );
        }
        return $clean;
    }

    private static function sanitize_milestones( array $milestones ) {
        return \HVACB\Loyalty\MilestoneRules::sanitize( $milestones );
    }

    private static function sanitize_rewards( array $rewards ) {
        $clean = array();
        $seen  = array();
        foreach ( $rewards as $reward ) {
            if ( ! is_array( $reward ) ) { continue;
            }
            $cost  = absint( $reward['cost'] ?? 0 );
            $label = sanitize_text_field( $reward['label'] ?? '' );
            $given = sanitize_key( (string) ( $reward['type'] ?? '' ) );
            $type  = in_array( $given, array( 'free_addon', 'percentage_discount', 'fixed_discount' ), true ) ? $given : 'fixed_discount';
            if ( '' === $label || ( ! empty( $reward['claimable'] ) && $cost < 1 ) ) { continue;
            }
            $id = sanitize_key( (string) ( $reward['id'] ?? '' ) );
            if ( '' === $id ) { $id = sanitize_title( $label );
            }
            if ( '' === $id ) { $id = 'rw_' . bin2hex( random_bytes( 4 ) );
            }
            while ( isset( $seen[ $id ] ) ) { $id .= 'x';
            }
            $seen[ $id ] = true;
            $row = array(
                'id'          => $id,
                'type'        => $type,
                'label'       => $label,
                'description' => sanitize_text_field( $reward['description'] ?? '' ),
                'cost'        => $cost,
                'active'      => ! isset( $reward['active'] ) || ! empty( $reward['active'] ),
                'claimable'   => ! empty( $reward['claimable'] ), // only deliberately exchangeable for points
                'valid_days'  => min( 3650, absint( $reward['valid_days'] ?? 0 ) ),
                'eligible_variations' => \HVACB\Loyalty\RewardEligibility::ids( $reward['eligible_variations'] ?? array() ),
                'excluded_variations' => \HVACB\Loyalty\RewardEligibility::ids( $reward['excluded_variations'] ?? array() ),
            );
            if ( 'fixed_discount' === $type ) {
                $row['value'] = max( 0, (float) ( $reward['value'] ?? 0 ) );
                if ( $row['value'] <= 0 ) { $row['active'] = false; // a discount of nothing is never offered
                }
            } elseif ( 'percentage_discount' === $type ) {
                $row['percent'] = max( 0, min( 100, (float) ( $reward['percent'] ?? 0 ) ) );
                $row['max_discount'] = max( 0, (float) ( $reward['max_discount'] ?? 0 ) );
                if ( $row['percent'] <= 0 || $row['max_discount'] <= 0 ) { $row['active'] = false;
                }
            } else {
                $row['variation_id'] = absint( $reward['variation_id'] ?? 0 );
                if ( ! self::variation_ok( $row['variation_id'] ) ) { $row['active'] = false; // no usable service chosen: never offered
                }
            }
            $clean[] = $row;
        }
        return $clean;
    }

    /**
     * The owner's rule for one booking. "one" (the default): a customer uses points OR one voucher, never both.
     * "combine": a voucher and points together. A voucher can be a fixed amount, a percentage or a free service.
     */
    public static function one_reward_only() {
        return 'one' === self::configuration()['reward_mix'];
    }

    /** One voucher per booking: the owner's voucher setting, or always when only one reward is allowed. */
    public static function single_voucher() {
        return self::one_reward_only() || 'single' === self::configuration()['voucher_stack_policy'];
    }

    public static function point_label( $points = 1 ) {
        return TerminologyRegistry::label( 'point', absint( $points ) );
    }
}
