<?php
namespace HVACB\Admin;

use HVACB\Growth\ReferralAttribution;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\MyCredLedger;
use HVACB\Marketing\MarketingSync;
use HVACB\Marketing\CampaignBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Manages independent Growth Boosters from the main Loyalty setup.
 * Settings can always be saved independently while paused. The activation
 * gate is separate from saving, and cannot be bypassed with a crafted POST.
 */
final class GrowthBoosterLifecycle {
    const QA_OPTION = 'hvacb_growth_release_qa_v1';

    /**
     * Fresh installations keep programs configured, but disabled until ready.
     * Never create or enable a marketing email during installation.
     */
    public static function register(): void {
        add_action( 'init', static function () {
            if ( false === get_option( ReferralAttribution::SETTINGS, false ) &&
                (int) get_option( \HVACB\Database\Installer::OPTION, 0 ) >= 15 ) {
                self::install_defaults();
            }
        }, 20 );
        add_action( 'admin_init', array( __CLASS__, 'sync_delivery' ), 50 );
    }

    /** Fresh installations configure the reward rules but require explicit activation. */
    public static function install_defaults(): void {
        if ( false === get_option( ReferralAttribution::SETTINGS, false ) ) {
            add_option( ReferralAttribution::SETTINGS, array(
                'referral_enabled' => false,
                'winback_enabled' => false,
                'referral_points' => 150, 'friend_percent' => 5,
                'friend_cap_minor' => (int) round( \HVACB\Core\RegionProfile::scale_money( 200 ) * ( 10 ** \HVACB\Support\Currency::decimals() ) ),
                'referral_min_minor' => (int) round( \HVACB\Core\RegionProfile::scale_money( 1500 ) * ( 10 ** \HVACB\Support\Currency::decimals() ) ),
                'winback_days' => 90, 'winback_cooldown' => 180,
                'winback_reward_id' => \HVACB\Growth\WinBackRewardOptions::ID,
                'winback_kind' => 'amount', 'winback_amount' => \HVACB\Core\RegionProfile::scale_money( 200 ), 'winback_validity' => 30,
            ), '', false );
        }
        // Seed only a brand-new loyalty account; never replace existing owner rules.
        if ( false === get_option( RewardsService::OPTION, false ) ) {
            $cfg = RewardsService::apply_template( 'simple' );
            $cfg['enabled'] = true;
            $cfg['rewards'][] = self::default_winback_reward();
            add_option( RewardsService::OPTION, $cfg, '', false );
        }
        self::sync_delivery();
    }

    private static function default_winback_reward(): array {
        return array(
            'id' => \HVACB\Growth\WinBackRewardOptions::ID,
            'label' => 'Welcome Back · Return Reward',
            'description' => 'Time-limited reward for returning customers',
            'type' => 'fixed_discount', 'value' => \HVACB\Core\RegionProfile::scale_money( 200 ), 'valid_days' => 30,
            'cost' => 0, 'active' => true, 'claimable' => false,
            'eligible_variations' => array(), 'excluded_variations' => array(),
        );
    }

    /**
     * Reconcile old managed Win-Back email when visiting admin. Reward rules
     * may be on, but MailerPress must NEVER be auto-created or activated.
     * Only the requested, explicitly linked workflow remains authorized.
     */
    public static function sync_delivery(): void {
        $old = CampaignBuilder::status( 'winback' );
        if ( empty( $old['enabled'] ) ) { return;
        }
        $selected = \HVACB\Marketing\MarketingPrograms::status( 'winback' );
        if ( ! $selected['requested'] || 'active' !== $selected['state'] ||
            (int) $selected['workflow_id'] !== (int) $old['workflow'] ) {
            CampaignBuilder::set_managed_winback( false );
        }
    }





    /** Read-only checklist. [bool, plain-language description] */
    public static function checks( string $scope ): array {
        if ( ! in_array( $scope, array( 'winback', 'referral' ), true ) ) { return array();
        }
        $base = array(
            array( RewardsService::enabled(), 'Core loyalty program enabled' ),
            array( class_exists( '\FluentCart\App\Services\AdminOrderPricing' ),
                'Order pricing available' ),
        );
        if ( 'referral' === $scope ) {
            $base[] = array( (int) get_option( \HVACB\Database\Installer::OPTION, 0 ) >= 15,
                'Referral attribution database installed' );
            $base[] = array( MyCredLedger::available() && MyCredLedger::history_available(),
                'Points ledger and transaction history available' );
        } else {
            $cfg = RewardsService::configuration();
            $reward_found = false;
            foreach ( (array) ( $cfg['rewards'] ?? array() ) as $reward ) {
                if ( \HVACB\Growth\WinBackRewardOptions::valid( $reward ) ) { $reward_found = true;
                }
            }
            $base[] = array( $reward_found, 'Native Win-Back reward configured' );
            // Marketing readiness is separate and displayed from the unified
            // engagement state. A reward must never depend on a second mailer.
        }
        return $base;
    }

    public static function ready( string $scope ): bool {
        $checks = self::checks( $scope );
        if ( ! $checks ) { return false;
        }
        foreach ( $checks as $check ) {
            if ( empty( $check[0] ) ) { return false;
            }
        }
        return true;
    }

    public static function change( array $input ) {
        if ( ! current_user_can( 'hvacb_manage_rewards' ) ) {
            return new \WP_Error( 'growth_permission', 'You are not allowed to change growth programs.' );
        }
        $scope = sanitize_key( (string) ( $input['growth_scope'] ?? '' ) );
        $command = sanitize_key( (string) ( $input['growth_command'] ?? '' ) );
        if ( ! in_array( $scope, array( 'winback', 'referral' ), true ) ||
            ! in_array( $command, array( 'activate', 'pause' ), true ) ) {
            return new \WP_Error( 'growth_invalid', 'Choose a supported growth program and action.' );
        }
        $field = 'winback' === $scope ? 'winback_enabled' : 'referral_enabled';
        $settings = get_option( ReferralAttribution::SETTINGS, array() );
        $settings = is_array( $settings ) ? $settings : array();

        if ( 'pause' === $command ) {
            $was_active = ! empty( $settings[$field] );
            $settings[$field] = false;
            $saved = update_option( ReferralAttribution::SETTINGS, $settings, false );
            if ( $was_active && ! $saved ) {
                return new \WP_Error( 'growth_transition_failed', 'The selected booster could not be paused.' );
            }
            // Native loyalty and its marketing workflow share a pause decision,
            // without allowing marketing changes to switch off native rewards.
            $mail = \HVACB\Marketing\MarketingActivation::pause( 'winback' === $scope ? 'winback' : 'referrals' );
            if ( empty( $mail['success'] ) || ! empty( $mail['in_flight_jobs'] ) ) {
                return new \WP_Error( 'growth_pause_email',
                    'The reward program is paused, but a marketing delivery needs attention. Review the connected campaign.' );
            }
            return 'growth_paused';
        }

        if ( ! empty( $settings[$field] ) ) { return 'growth_already_active';
        }
        if ( ! \HVACB\Marketing\ActivationReadiness::growth( $scope )['ready'] ) {
            return new \WP_Error( 'growth_not_ready', 'Complete the required configuration before activating this program.' );
        }

        if ( 'referral' === $scope ) {
            $settings[$field] = true;
            if ( ! update_option( ReferralAttribution::SETTINGS, $settings, false ) ) {
                return new \WP_Error( 'growth_transition_failed', 'Referral activation could not be saved.' );
            }
            return 'growth_activated';
        }

        // Missing reward configuration blocks activation. Do not invent benefits.
        $settings[$field] = true;
        if ( ! update_option( ReferralAttribution::SETTINGS, $settings, false ) ) {
            return new \WP_Error( 'growth_transition_failed', 'Win-Back activation could not be saved.' );
        }
        // Enabling a reward rule does not authorize promotional email delivery.
        self::sync_delivery();
        return 'growth_activated';
    }
}
