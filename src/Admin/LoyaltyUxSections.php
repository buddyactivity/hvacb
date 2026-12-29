<?php
namespace HVACB\Admin;
defined('ABSPATH') || exit;

/** Layout-only wrappers around the existing loyalty forms and reward editors. */
final class LoyaltyUxSections {
    public static function notice(): void {
        $code = sanitize_key((string) ($_GET['notice'] ?? ''));
        $messages = array(
            'preset_applied' => 'Selected rewards were added as drafts. Enable them individually in My Rewards.',
            'preset_select' => 'Choose at least one new reward to add.',
            'preset_duplicate' => 'A selected reward is already in My Rewards. Edit it there instead of adding a duplicate.',
            'preset_invalid' => 'Choose a valid preset.',
            'preset_average' => 'Please enter a valid typical booking amount.',
            'preset_service' => 'Select the required services in Products.',
            'preset_custom_invalid' => 'Check reward values, visit conditions and increasing spending tiers.',
            'preset_failed' => 'Could not import rewards. Original settings were restored.',
            'preset_busy' => 'Another preset import is in progress.',
            'rule_limit' => 'There is not enough room for more reward rules.',
            'growth_saved' => 'Program settings saved. Other programs have not been paused or changed.',
            'growth_invalid' => 'Review the selected reward values and eligibility.',
            'growth_save_failed' => 'Could not save the selected Win-Back settings.',
            'growth_activated' => 'Selected growth program activated.',
            'growth_paused' => 'Selected growth program paused.',
        );
        if (!isset($messages[$code])) { return;
        }
        $success = in_array($code, array('preset_applied','growth_saved','growth_activated','growth_paused'), true);
        echo '<div class="notice notice-' . ($success?'success':'warning') . ' inline"><p>' . esc_html($messages[$code]) . '</p></div>';
    }

    /** Core Settings: what customers earn and spend, in plain words (see LoyaltyCoreSettings). */
    public static function core(): void {
        echo '<div class="hvacb-feature-head"><h2>Core Settings</h2><p>How customers earn points on bookings and how they can spend them. Extra rewards are set up under My Rewards and the Preset Library; adding them does not change these settings.</p></div>';
        LoyaltyCoreSettings::render();
    }

    public static function growth(): void {
        self::notice();
        echo '<div class="hvacb-feature-head"><h2>Growth Programs</h2><p>Configure both growth programs independently. Changes affect future rewards; review customized email wording separately.</p></div>';
        ob_start();
        GrowthAddonsPage::render();
        $html = (string) ob_get_clean();
        // The prior UI disabled the Win-Back Save button while active. The new
        // handler snapshots newly configured benefits without pausing it.
        $html = preg_replace('~(<button class="button button-primary hvacb-growth-save" type="submit")[^>]*(>Save Win-Back settings</button>)~', '$1$2', $html, 1);
        // Referral transaction history belongs on Activity, not duplicated in setup.
        $activity_start = strpos($html, '<section id="hvacb-referral-activity"');
        $growth_end = strrpos($html, '</section>');
        if (false !== $activity_start && false !== $growth_end && $growth_end > $activity_start) {
            $html = substr($html, 0, $activity_start) . substr($html, $growth_end);
        }
        $html = str_replace('· <strong>Release QA:</strong> Not required to enable', '', $html);
        $html = str_replace('Email, booking and refund tests must still pass before turning Win-Back on.',
            'Review email wording and delivery readiness before sending invitations.', $html);
        echo $html; // Existing HVACB view generates escaped, trusted admin HTML.
    }

    public static function rewards(): void {
        if (!current_user_can('hvacb_manage_rewards')) { return;
        }
        $view=sanitize_key((string)($_GET['view'] ?? 'journey'));
        if (!in_array($view,array('journey','rules','simulate'),true)) { $view='journey';
        }
        if (!empty($_GET['edit'])||!empty($_GET['new'])) { $view='rules';
        }
        $notice=sanitize_key((string)($_GET['notice'] ?? ''));
        // Return to management after a native create/edit/toggle action, not to the journey summary.
        if (0===strpos($notice,'offer_') || 0===strpos($notice,'rule_') ||
            in_array($notice,array('stale_rule','missing_rule','archived_rule','confirm_delete',
                'invalid_offer','invalid_service','invalid_amount','invalid_rule','cannot_toggle',
                'missing_reward','duplicate_first_booking','historical_rule','service_required'),true)) { $view='rules';
        }
        $messages=array(
            'offer_created'=>'Reward created. Review its status under All Rewards.',
            'offer_updated'=>'Reward saved. Changes apply to future qualifying bookings.',
            'offer_duplicated'=>'Reward duplicated as a draft.',
            'offer_deleted'=>'Unused reward deleted.',
            'offer_archived'=>'Reward archived; previously issued benefits remain recorded.',
            'rule_updated'=>'Reward status updated.',
            'stale_rule'=>'This reward changed. Reload the editor before saving.',
            'missing_rule'=>'The selected reward is no longer available.',
            'archived_rule'=>'Archived rewards cannot be edited or duplicated.',
            'confirm_delete'=>'Confirm the deletion first.',
            'invalid_offer'=>'Check the reward type, amount and qualification rules.',
            'invalid_service'=>'Select valid services.',
            'invalid_amount'=>'Enter a valid minimum paid amount.',
            'invalid_rule'=>'Review reward conditions before saving.',
            'cannot_toggle'=>'Unable to enable this reward.',
            'missing_reward'=>'This rule is missing its reward definition.',
            'duplicate_first_booking'=>'Another first-booking gift is already enabled.',
            'historical_rule'=>'This reward already issued benefits. Duplicate it to change terms.',
            'rule_limit'=>'The maximum number of rewards has been reached.',
            'service_required'=>'Choose at least one service for service-specific visits.'
        );
        if(isset($messages[$notice])) {
            $ok=in_array($notice,array('offer_created','offer_updated','offer_duplicated','offer_deleted','offer_archived','rule_updated'),true);
            echo '<div class="notice notice-'.($ok?'success':'warning').' inline"><p>'.esc_html($messages[$notice]).'</p></div>';
        }
        echo '<div class="hvacb-feature-head"><div><h2>My Rewards</h2>';
        echo '<p>Understand the customer journey, manage grouped rewards, or preview an example booking without issuing anything.</p></div>';
        echo '<a class="button" href="'.esc_url(add_query_arg(array('page'=>RewardsHubPage::PAGE,'tab'=>'presets'),admin_url('admin.php'))).'">Explore preset library</a></div>';
        echo '<nav class="hvacb-my-rewards-views" aria-label="My Rewards views">';
        foreach(array('journey'=>'Customer Journey','rules'=>'All Rewards','simulate'=>'Try a Booking') as $key=>$label) {
            echo '<a class="'.($view===$key?'is-current':'').'" href="'.esc_url(LoyaltyRewardPresenter::base_url($key)).'">'.
                esc_html($label).'</a>';
        }
        echo '</nav>';
        $items=LoyaltyRewardPresenter::data();
        if($view==='rules') { LoyaltyRewardsManagerPage::render($items);
        } elseif($view==='simulate') { LoyaltyBookingPreviewPage::render($items);
        } else { LoyaltyCustomerJourneyPage::render($items);
        }
    }
}
