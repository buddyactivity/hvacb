<?php
namespace HVACB\Admin;

use HVACB\Growth\RewardsService;
use HVACB\Loyalty\UnifiedRuleStore;

defined('ABSPATH') || exit;

/** Add independently selected preset offers to the existing unified rule engine. */
final class LoyaltyPresetImport {
    const SOURCES_OPTION = 'hvacb_loyalty_reward_sources_v1';

    public static function boot(): void {
        add_action('admin_init', array(__CLASS__, 'handle'), 5);
    }

    public static function sources(): array {
        $raw = get_option(self::SOURCES_OPTION, array());
        return is_array($raw) ? $raw : array();
    }

    public static function already_added(string $key, int $index, array $sources = array()): bool {
        if (!$sources) { $sources = self::sources();
        }
        foreach ($sources as $id => $origin) {
            if (($origin['preset'] ?? '') === $key &&
                (int) ($origin['index'] ?? -1) === $index &&
                UnifiedRuleStore::find((string) $id)) { return true;
            }
        }
        return false;
    }

    public static function handle(): void {
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '') ||
            ('import_preset_rewards' !== sanitize_key((string) ($_POST['unified_action'] ?? '')))) { return;
        }
        if (!current_user_can('hvacb_manage_rewards')) { wp_die('Not authorized.', '', array('response' => 403));
        }
        check_admin_referer(LoyaltyUnifiedPage::NONCE, 'unified_nonce');
        $post = wp_unslash($_POST);
        $result = self::apply($post);
        $notice = is_wp_error($result) ? $result->get_error_code() : $result;
        wp_safe_redirect(add_query_arg(array(
            'page' => RewardsHubPage::PAGE, 'tab' => 'presets',
            'preset' => sanitize_key((string) ($post['preset_key'] ?? 'order_booster')),
            'notice' => $notice
        ), admin_url('admin.php')));
        exit;
    }

    public static function apply(array $post) {
        if (!current_user_can('hvacb_manage_rewards')) { return new \WP_Error('preset_denied', 'Not authorized.');
        }
        $key = sanitize_key((string) ($post['preset_key'] ?? ''));
        $estimate = LoyaltyPresetEstimate::suggest(RewardCatalogueEditor::services());
        $average = (float) ($post['preset_average'] ?? $estimate['amount']);
        $free = absint($post['preset_free_service'] ?? 0);
        $services = is_array($post['preset_services'] ?? null) ? array_map('absint', $post['preset_services']) : array();
        $preview = LoyaltyPresetLibrary::build($key, $average, $free, $services);
        if (is_wp_error($preview)) { return $preview;
        }
        $preview = LoyaltyPresetCustomization::customize($preview, $post);
        if (is_wp_error($preview)) { return $preview;
        }
        $selected = is_array($post['selected_offers'] ?? null) ? array_unique(array_map('absint', $post['selected_offers'])) : array();
        $selected = array_values(array_filter($selected, static function ($i) use ($preview) {
            return array_key_exists($i, $preview['offers']);
        }));
        if (!$selected) { return new \WP_Error('preset_select', 'Choose at least one reward to add.');
        }

        global $wpdb;
        $lock = 'hvacb_preset_' . (int) get_current_blog_id();
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, 8))) {
            return new \WP_Error('preset_busy', 'Another import is in progress.');
        }
        try {
            $sources = self::sources();
            foreach ($selected as $index) {
                if (self::already_added($key, (int) $index, $sources)) {
                    return new \WP_Error('preset_duplicate', 'A selected reward was already imported. Edit it in My Rewards.');
                }
            }
            if (count(UnifiedRuleStore::all()) + count($selected) > UnifiedRuleStore::MAX_RULES) {
                return new \WP_Error('rule_limit', 'Too many reward rules. Remove unused drafts first.');
            }
            $old_config = get_option(RewardsService::OPTION, false);
            $old_rules = get_option(UnifiedRuleStore::OPTION, false);
            $old_sources = get_option(self::SOURCES_OPTION, false);
            $batch = bin2hex(random_bytes(5));
            // Preserve exclusive spending-tier grouping across separate imports
            // from the same preset, so adding another tier cannot double-award.
            $tier_group = 'preset_' . $batch;
            foreach ($sources as $id => $origin) {
                if (($origin['preset'] ?? '') !== $key) { continue;
                }
                $saved = UnifiedRuleStore::find((string) $id);
                if ($saved && !empty($saved['tier_group']) && empty($saved['archived'])) {
                    $tier_group = (string) $saved['tier_group'];
                    break;
                }
            }
            $added = array();
            try {
                foreach ($selected as $index) {
                    $offer = $preview['offers'][$index];
                    if (!empty($offer['tier_group'])) { $offer['tier_group'] = $tier_group;
                    }
                    $offer['activate_now'] = 0;
                    $created = LoyaltyOfferLifecycle::create($offer, RewardsService::configuration());
                    if (is_wp_error($created)) { throw new \RuntimeException($created->get_error_message());
                    }
                    $rules = UnifiedRuleStore::all();
                    $last = end($rules);
                    if (empty($last['id'])) { throw new \RuntimeException('No reward rule was saved.');
                    }
                    $id = (string) $last['id'];
                    $added[] = $id;
                    $sources[$id] = array(
                        'preset' => $key, 'index' => (int) $index,
                        'batch' => $batch, 'created_at' => current_time('mysql', true)
                    );
                }
                // Preset imports intentionally never change Core Settings, even if a stale form submits legacy parameters.
                update_option(self::SOURCES_OPTION, $sources, false);
            } catch (\Throwable $e) {
                if (false === $old_config) { delete_option(RewardsService::OPTION);
                } else { update_option(RewardsService::OPTION, $old_config, false);
                }
                if (false === $old_rules) { delete_option(UnifiedRuleStore::OPTION);
                } else { update_option(UnifiedRuleStore::OPTION, $old_rules, false);
                }
                if (false === $old_sources) { delete_option(self::SOURCES_OPTION);
                } else { update_option(self::SOURCES_OPTION, $old_sources, false);
                }
                return new \WP_Error('preset_failed', 'Import could not be saved. Previous settings restored.');
            }
            return 'preset_applied';
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
