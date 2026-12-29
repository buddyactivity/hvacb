<?php
namespace HVACB\Admin;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\UnifiedRuleStore;
use HVACB\Support\Currency;
defined('ABSPATH') || exit;

final class LoyaltyPresetLibraryPage {
    public static function render(): void {
        $catalog = LoyaltyPresetLibrary::catalogue();
        $key = sanitize_key((string) ($_GET['preset'] ?? 'order_booster'));
        if (!isset($catalog[$key])) { $key = 'order_booster';
        }
        $services = RewardCatalogueEditor::services();
        $estimate = LoyaltyPresetEstimate::suggest($services);
        $average = isset($_GET['preset_average']) ? (float) $_GET['preset_average'] : (float) $estimate['amount'];
        $free = absint($_GET['preset_free_service'] ?? 0);
        $selected = is_array($_GET['preset_services'] ?? null) ? array_map('absint', wp_unslash($_GET['preset_services'])) : array();
        $preview = LoyaltyPresetLibrary::build($key, $average, $free, $selected);
        $sources = LoyaltyPresetImport::sources();
        $base = add_query_arg(array('page'=>RewardsHubPage::PAGE,'tab'=>'presets'),admin_url('admin.php'));
        echo '<section class="hvacb-preset-library"><div class="hvacb-feature-head"><h2>Choose rewards from a preset</h2>';
        echo '<p>Start with one strategy and add rewards from any other. Existing programs continue running.</p></div>';
        echo '<div class="hvacb-preset-card-grid">';
        foreach ($catalog as $id=>$info) {
            echo '<a class="hvacb-preset-choice ' . ($id===$key?'is-selected':'') . '" href="' . esc_url(add_query_arg(array('preset'=>$id,'preset_average'=>$average),$base)) . '">';
            echo '<span class="hvacb-preset-choice-icon">' . esc_html($info['icon']) . '</span><strong>' . esc_html($info['name']) . '</strong><span>' . esc_html($info['goal']) . '</span></a>';
        }
        echo '</div><div class="hvacb-preset-workspace"><h2>' . esc_html($catalog[$key]['name']) . '</h2>';
        echo '<p>' . esc_html($catalog[$key]['summary']) . '</p>';
        echo '<p class="description">This is a set of suggested rewards. Importing does not alter your regular points policy or existing campaigns.</p>';
        echo '<form method="get" class="hvacb-preset-preview-form"><input type="hidden" name="page" value="' . esc_attr(RewardsHubPage::PAGE) . '"><input type="hidden" name="tab" value="presets"><input type="hidden" name="preset" value="' . esc_attr($key) . '">';
        echo '<label>Expected typical booking amount (' . esc_html(Currency::symbol()) . ') <input type="number" min="1" max="10000000" step="0.01" name="preset_average" value="' . esc_attr((string)$average) . '"></label>';
        echo '<p class="description hvacb-preset-estimate-hint">' . esc_html(
            isset($_GET['preset_average'])
                ? 'Your chosen estimate is used to calculate example reward amounts. It is not a report of past bookings, and you can revise it at any time.'
                : $estimate['hint']
        ) . '</p>';
        if (!empty($catalog[$key]['requires_free'])) {
            echo '<label>Complimentary service <select name="preset_free_service"><option value="0">Choose service</option>';
            foreach ($services as $id=>$v) { echo '<option value="' . (int)$id . '" ' . selected($id,$free,false) . '>' . esc_html($v['label']) . '</option>';
            }
            echo '</select></label>';
        }
        if (!empty($catalog[$key]['requires_services'])) {
            echo '<label>Qualifying services <select multiple size="4" name="preset_services[]">';
            foreach ($services as $id=>$v) { echo '<option value="' . (int)$id . '" ' . selected(in_array((int)$id,$selected,true),true,false) . '>' . esc_html($v['label']) . '</option>';
            }
            echo '</select></label>';
        }
        echo '<button class="button" type="submit">Update suggestions</button></form>';
        if (is_wp_error($preview)) {
            echo '<p class="notice notice-warning inline" style="padding:12px">' . esc_html($preview->get_error_message()) . '</p></div></section>';
            return;
        }
        echo '<form method="post" class="hvacb-preset-import-form">';
        wp_nonce_field(LoyaltyUnifiedPage::NONCE,'unified_nonce');
        echo '<input type="hidden" name="unified_action" value="import_preset_rewards"><input type="hidden" name="preset_key" value="' . esc_attr($key) . '">';
        echo '<input type="hidden" name="preset_average" value="' . esc_attr((string)$average) . '"><input type="hidden" name="preset_free_service" value="' . (int)$free . '">';
        foreach ($selected as $id) { echo '<input type="hidden" name="preset_services[]" value="' . (int)$id . '">';
        }
        $available=0;
        foreach ($preview['offers'] as $i=>$offer) {
            $already=LoyaltyPresetImport::already_added($key,(int)$i,$sources);
            if (!$already) { $available++;
            }
            echo '<article class="hvacb-preset-reward"><div class="hvacb-preset-reward-main">';
            echo '<label><input type="checkbox" name="selected_offers[]" value="' . (int)$i . '" ' . ($already?'disabled':'checked') . '> <strong>' . esc_html($offer['title']) . '</strong></label>';
            echo '<span class="hvacb-badge ' . ($already?'hvacb-badge--muted':'hvacb-badge--info') . '">' . ($already?'Already added':'New draft') . '</span></div>';
            echo '<p class="description">' . esc_html($offer['description']??'Customer loyalty benefit') . '</p>';
            echo '<div class="hvacb-preset-reward-summary">';
            if ($offer['kind']==='points') { $benefit = number_format_i18n((int)($offer['points']??0)) . ' bonus points';
            } elseif ($offer['kind']==='amount') { $benefit = Currency::symbol() . number_format_i18n((float)($offer['amount']??0), 0) . ' discount voucher';
            } elseif ($offer['kind']==='percentage') { $benefit = (float)($offer['percent']??0) . '% off (maximum ' . Currency::symbol() . number_format_i18n((float)($offer['max_discount']??0),0) . ')';
            } else { $benefit = 'Complimentary selected service';
            }
            $trigger = $offer['trigger'] ?? '';
            if ($trigger==='spend') { $condition = 'On a qualifying booking of ' . Currency::symbol() . number_format_i18n((float)($offer['min_amount']??0), 0) . ' or more';
            } elseif ($trigger==='first_booking') { $condition = 'On a first qualifying booking of ' . Currency::symbol() . number_format_i18n((float)($offer['min_amount']??0), 0) . ' or more';
            } elseif ($trigger==='visit' || $trigger==='service_visits') { $condition = 'After qualifying visit ' . (int)($offer['visit']??1);
            } else { $condition = 'After a qualifying booking';
            }
            echo '<div><small>Customer receives</small><strong>' . esc_html($benefit) . '</strong></div>';
            echo '<div><small>Earned when</small><strong>' . esc_html($condition) . '</strong></div>';
            echo '</div>';
            echo '<details><summary>Customize amounts and conditions</summary><div class="hvacb-preset-reward-fields">';
            echo '<label>Reward name <input type="text" maxlength="120" required name="preset_offer[' . (int)$i . '][title]" value="' . esc_attr($offer['title']) . '"></label>';
            foreach (array('points'=>'Bonus points','amount'=>'Discount amount','percent'=>'Discount percentage','max_discount'=>'Maximum discount','min_amount'=>'Minimum booking','visit'=>'Qualifying visit','every'=>'Repeat every N visits','valid_days'=>'Voucher validity (days)','max_per_customer'=>'Maximum per customer') as $field=>$label) {
                $show=($field==='points'&&$offer['kind']==='points') ||
                    ($field==='amount'&&$offer['kind']==='amount') ||
                    (in_array($field,array('percent','max_discount'),true)&&$offer['kind']==='percentage') ||
                    ($field==='min_amount'&&in_array($offer['trigger'],array('spend','first_booking'),true)) ||
                    (in_array($field,array('visit','every'),true)&&in_array($offer['trigger'],array('visit','service_visits'),true)) ||
                    ($field==='valid_days'&&$offer['kind']!=='points'&&$offer['trigger']!=='first_booking') ||
                    ($field==='max_per_customer'&&$offer['trigger']!=='first_booking');
                if (!$show) { continue;
                }
                $step=in_array($field,array('amount','max_discount','min_amount'),true)?'0.01':($field==='percent'?'0.1':'1');
                echo '<label>' . esc_html($label) . ' <input type="number" min="0" step="' . esc_attr($step) . '" name="preset_offer[' . (int)$i . '][' . esc_attr($field) . ']" value="' . esc_attr((string)($offer[$field]??0)) . '"></label>';
            }
            echo '</div></details></article>';
        }
        $cfg=RewardsService::configuration();
        echo '<div class="hvacb-preset-import-options"><h3>Core Settings are kept separate</h3>';
        echo '<p>Your regular points policy is not changed by importing rewards. Current earning: ' .
            esc_html('percentage'===$cfg['earning_mode'] ?
                ((float)$cfg['earning_percentage']>0 ? $cfg['earning_percentage'].'% of eligible paid spending' : 'No regular booking points') :
                $cfg['booking_points'].' points per eligible booking') .
            '; redemption limit: ' . (int)$cfg['redeem_percentage'] . '%.</p>';
        echo '<p class="description">To change these settings, use Core Settings separately. Refer & Reward and Win-Back are not paused.</p>';
        echo '<a class="button" href="' . esc_url(add_query_arg(array('page'=>RewardsHubPage::PAGE,'tab'=>'core'),admin_url('admin.php'))) . '">View Core Settings</a> ';
        echo '<button class="button button-primary" type="submit" ' . (!$available?'disabled':'') . '>Add selected rewards as drafts</button> ';
        echo '<a class="button" href="' . esc_url(add_query_arg(array('page'=>RewardsHubPage::PAGE,'tab'=>'offers'),admin_url('admin.php'))) . '">Manage my rewards</a>';
        echo '</div></form></div></section>';
    }
}
