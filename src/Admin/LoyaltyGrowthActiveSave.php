<?php
namespace HVACB\Admin;
use HVACB\Growth\ReferralAttribution;
use HVACB\Growth\RewardsService;
defined('ABSPATH') || exit;

/** Update future Win-Back terms without pausing an already-running program. */
final class LoyaltyGrowthActiveSave {
    public static function boot(): void {
        add_action('admin_init', array(__CLASS__, 'handle'), 5);
    }

    public static function handle(): void {
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '') ||
            sanitize_key((string) ($_POST['unified_action'] ?? '')) !== 'growth_addons_save' ||
            !in_array(sanitize_key((string) ($_POST['growth_scope'] ?? '')), array('winback','referral'), true)) { return;
        }
        $current = ReferralAttribution::settings();
        if (!current_user_can('hvacb_manage_rewards')) { wp_die('Not authorized.', '', array('response'=>403));
        }
        check_admin_referer(LoyaltyUnifiedPage::NONCE, 'unified_nonce');
        $post = wp_unslash($_POST);
        $scope = sanitize_key((string) ($post['growth_scope'] ?? ''));
        $result = 'winback' === $scope && !empty($current['winback_enabled']) ? self::save($post) : GrowthAddonsPage::save($post);
        wp_safe_redirect(add_query_arg(array(
            'page'=>RewardsHubPage::PAGE,'tab'=>'growth',
            'notice'=>is_wp_error($result) ? ('growth_save_failed' === $result->get_error_code() ? 'growth_save_failed' : 'growth_invalid') : 'growth_saved'
        ),admin_url('admin.php')));
        exit;
    }

    public static function save(array $post) {
        $days = absint($post['winback_days'] ?? 0);
        $cooldown = absint($post['winback_cooldown'] ?? 180);
        if ($days < 30 || $days > 730 || $cooldown < 30 || $cooldown > 3650) {
            return new \WP_Error('growth_invalid', 'Inactivity and cooldown dates are invalid.');
        }
        $draft = \HVACB\Growth\WinBackRewardOptions::from_post($post);
        if (is_wp_error($draft)) { return $draft;
        }
        $settings = get_option(ReferralAttribution::SETTINGS, array());
        if (!is_array($settings)) { $settings = array();
        }
        $config = RewardsService::configuration();
        $found = false;
        $id = \HVACB\Growth\WinBackRewardOptions::ID;
        foreach ($config['rewards'] as &$reward) {
            if ((string) ($reward['id'] ?? '') === $id) {
                $reward = $draft;
                $found = true;
                break;
            }
        }
        unset($reward);
        if (!$found) { $config['rewards'][] = $draft;
        }
        if (!is_array(RewardsService::save_configuration($config))) {
            return new \WP_Error('growth_save_failed', 'Could not save Win-Back reward.');
        }
        $settings['winback_reward_id'] = $id;
        $settings['winback_days'] = $days;
        $settings['winback_cooldown'] = $cooldown;
        $settings['winback_validity'] = (int) $draft['valid_days'];
        $settings['winback_kind'] = \HVACB\Growth\WinBackRewardOptions::kind($draft);
        $settings['winback_amount'] = (float) ($draft['value'] ?? 0);
        $settings['winback_percent'] = (float) ($draft['percent'] ?? 0);
        $settings['winback_max_discount'] = (float) ($draft['max_discount'] ?? 0);
        $settings['winback_free_variation'] = (int) ($draft['variation_id'] ?? 0);
        // Preserve both activation flags and unrelated referral settings.
        update_option(ReferralAttribution::SETTINGS, $settings, false);
        return true;
    }
}
