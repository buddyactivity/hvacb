<?php
namespace HVACB\Admin;

use HVACB\Growth\RewardsService;
use HVACB\Loyalty\UnifiedRuleStore;
use HVACB\Support\Currency;

defined('ABSPATH') || exit;

/** Plain-language descriptions of native saved loyalty rules; never issues rewards. */
final class LoyaltyRewardPresenter {
    public static function data(): array {
        $cfg = RewardsService::configuration();
        $sources = LoyaltyPresetImport::sources();
        $presets = LoyaltyPresetLibrary::catalogue();
        $services = RewardCatalogueEditor::services();
        $rewards = array();
        foreach ((array) ($cfg['rewards'] ?? array()) as $item) { $rewards[(string)($item['id'] ?? '')] = $item;
        }
        $items = array();
        foreach (UnifiedRuleStore::all() as $rule) {
            $origin = $sources[$rule['id']] ?? array();
            $preset = is_array($origin) ? (string)($origin['preset'] ?? '') : '';
            $reward = $rewards[$rule['reward']] ?? null;
            $items[] = array(
                'rule'=>$rule,
                'reward'=>$reward,
                'status'=>!empty($rule['archived']) ? 'Archived' : (!empty($rule['active']) ? 'Enabled' : 'Draft'),
                'name'=>(string)($rule['name'] ?? ''),
                'source'=>$preset && isset($presets[$preset]) ? $presets[$preset]['name'] : 'Custom Rewards',
                'source_key'=>$preset ?: 'custom',
                'benefit'=>self::benefit($rule,$reward,$services),
                'condition'=>self::condition($rule),
                'timing'=>self::timing($rule),
                'expiry'=>self::expiry($rule,$reward),
            );
        }
        return $items;
    }

    public static function benefit(array $rule, ?array $reward, array $services = array()): string {
        if ($rule['kind']==='points') { return number_format_i18n((int)$rule['points']).' bonus points';
        }
        if (!$reward) { return 'Reward definition missing — attention needed';
        }
        $kind=(string)($reward['type'] ?? '');
        if ($kind==='fixed_discount') { return Currency::show((int)round((float)($reward['value']??0)*100)).' discount voucher';
        }
        if ($kind==='percentage_discount') {
            return (float)($reward['percent']??0).'% discount voucher (maximum '.Currency::show((int)round((float)($reward['max_discount']??0)*100)).')';
        }
        if ($kind==='free_addon') {
            $id=(int)($reward['variation_id']??0);
            return 'Complimentary '.(string)($services[$id]['label']??'selected service');
        }
        return 'Unrecognized reward — attention needed';
    }

    public static function condition(array $rule): string {
        $trigger=(string)($rule['trigger']??'');
        $min=(int)($rule['min_paid_minor']??0);
        if ($trigger==='first_booking') { return 'First qualifying booking'.($min>0?' strictly above '.Currency::show($min):'');
        }
        if ($trigger==='spend') { return 'Qualifying paid booking of at least '.Currency::show($min);
        }
        if ($trigger==='booking') { return 'Every qualifying completed and paid booking';
        }
        $visit=(int)($rule['visit']??1);
        $extra=$trigger==='service_visits'?' of selected services':'';
        $repeat=(int)($rule['every']??0);
        return 'After visit '.$visit.$extra.($repeat>0 ? ' and every '.$repeat.' visits thereafter' : ' (once)');
    }

    public static function timing(array $rule): string {
        if ($rule['trigger']==='first_booking') { return 'Applied to the first qualifying order at checkout';
        }
        if ($rule['kind']==='points') { return 'Points earned after completion and payment';
        }
        return ($rule['delivery']==='scratch'?'Scratch-card reward after completion and payment':'Voucher earned after completion and payment').'; use on a future eligible booking';
    }

    public static function expiry(array $rule, ?array $reward): string {
        if ($rule['trigger']==='first_booking') { return 'Used in that booking';
        }
        if ($rule['kind']==='points') { return 'Core Settings point expiry applies';
        }
        if (!$reward) { return 'Not available';
        }
        $days=(int)($reward['valid_days']??0);
        return $days>0?$days.' days after issuance':'No voucher expiry';
    }

    public static function edit_url(array $rule): string {
        return add_query_arg(array('page'=>RewardsHubPage::PAGE,'tab'=>'offers','view'=>'rules','edit'=>$rule['id']),admin_url('admin.php'));
    }

    public static function base_url(string $view='journey'): string {
        return add_query_arg(array('page'=>RewardsHubPage::PAGE,'tab'=>'offers','view'=>$view),admin_url('admin.php'));
    }

    public static function stage(array $rule): string {
        if ($rule['trigger']==='first_booking') { return 'first';
        }
        if ($rule['trigger']==='spend') { return 'spend';
        }
        if ($rule['trigger']==='booking') { return 'every';
        }
        return 'visit_'.(int)$rule['visit'];
    }

    public static function status_count(array $items): array {
        $n=array('all'=>count($items),'enabled'=>0,'draft'=>0,'archived'=>0);
        foreach ($items as $item) {
            $key=strtolower($item['status']);
            if (isset($n[$key])) { $n[$key]++;
            }
        }
        return $n;
    }
}
