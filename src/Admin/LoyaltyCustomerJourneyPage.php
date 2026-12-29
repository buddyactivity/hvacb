<?php
namespace HVACB\Admin;
use HVACB\Growth\RewardsService;
use HVACB\Growth\ReferralAttribution;
use HVACB\Support\Currency;
defined('ABSPATH') || exit;

/** Read-only customer-journey summary sourced from current rules. */
final class LoyaltyCustomerJourneyPage {
    public static function render(array $items): void {
        $counts=LoyaltyRewardPresenter::status_count($items);
        $cfg=RewardsService::configuration();
        $growth=ReferralAttribution::settings();
        echo '<div class="hvacb-journey-heading"><div><h2>What will my customers receive?</h2>';
        echo '<p>Follow the customer from their first booking through later visits. Select a reward to edit its conditions.</p></div>';
        echo '<a class="button" href="'.esc_url(LoyaltyRewardPresenter::base_url('simulate')).'">Try a sample booking</a></div>';
        echo '<div class="hvacb-journey-facts">';
        self::metric($counts['all'],'Saved rewards');
        self::metric($counts['enabled'],'Enabled rules');
        self::metric($counts['draft'],'Draft rewards');
        echo '</div>';
        if ($counts['enabled']===0 && $counts['all']>0) {
            echo '<div class="hvacb-journey-note"><strong>You have '.(int)$counts['all'].' prepared rewards, but none are enabled.</strong>';
            echo '<p>Everything below is a preview of your saved setup—not a promise of rewards currently issued to customers. Enable individual rules in All Rewards.</p></div>';
        } elseif($counts['all']===0) {
            echo '<div class="hvacb-journey-note"><strong>No customer reward rules yet.</strong><p>Explore a preset or create your first rule to start a customer journey.</p></div>';
        } else {
            echo '<p class="description">Enabled rules are configured for qualifying bookings; actual issuance requires completed, paid and verified transactions. Draft rules are planning examples only.</p>';
        }
        $stages=array();
        $spend=array();$every=array();
        foreach($items as $item) {
            if($item['status']==='Archived') { continue;
            }
            $rule=$item['rule'];
            $group=LoyaltyRewardPresenter::stage($rule);
            if($group==='spend') { $spend[]=$item;
            } elseif($group==='every') { $every[]=$item;
            } else {
                $visit=$group==='first' ? 1 : (int)($rule['visit']??1);
                if(!isset($stages[$visit])) { $stages[$visit]=array();
                }
                $stages[$visit][]=$item;
            }
        }
        ksort($stages,SORT_NUMERIC);
        echo '<div class="hvacb-journey-timeline">';
        foreach($stages as $visit=>$rules) {
            echo '<section class="hvacb-journey-stage"><div class="hvacb-journey-marker">'.(int)$visit.'</div><div class="hvacb-journey-stage-body">';
            echo '<h3>'.esc_html($visit===1?'First booking':($visit===2?'Second visit':($visit===3?'Third visit':($visit===5?'Fifth visit':'Visit '.$visit)))).'</h3>';
            foreach($rules as $item) { self::item($item);
            }
            echo '</div></section>';
        }
        echo '</div>';
        if($every) {
            echo '<section class="hvacb-journey-section"><h3>Rewards after every qualifying booking</h3>';
            foreach($every as $item) { self::item($item);
            }
            echo '</section>';
        }
        if($spend) {
            usort($spend,static function($a,$b) {return $a['rule']['min_paid_minor']<=>$b['rule']['min_paid_minor'];});
            echo '<section class="hvacb-journey-section"><h3>Order Value Booster and spending incentives</h3>';
            echo '<p class="description">For rules sharing a tier group, only the highest eligible spending tier is earned on one booking. Other eligible visit rewards may also qualify.</p>';
            foreach($spend as $item) { self::item($item);
            }
            echo '</section>';
        }
        echo '<section class="hvacb-journey-section"><h3>Regular points &amp; growth programs</h3><div class="hvacb-journey-support-grid">';
        $earning='percentage'===$cfg['earning_mode'] ?
            ((float)$cfg['earning_percentage']>0 ? (float)$cfg['earning_percentage'].'% of eligible net paid spending' : 'No regular earning') :
            (int)$cfg['booking_points'].' points per eligible paid booking';
        self::support('Core points',$earning,RewardsService::enabled()?'Configured':'Shared engine off','core');
        self::support('Refer & Reward','Referrer and friend rewards on qualifying attributed first bookings',
            !empty($growth['referral_enabled'])?'Enabled in settings':'Paused','growth');
        self::support('Win-Back','Return incentive after '.(int)($growth['winback_days']??90).' days of inactivity',
            !empty($growth['winback_enabled'])?'Enabled in settings':'Paused','growth');
        echo '</div></section>';
        echo '<p class="description">Important: new vouchers are earned after the qualifying completed and paid booking and normally used later. Redeeming existing vouchers or points during checkout is a separate step, subject to eligibility and voucher stacking. Visit counts use completed and paid bookings, not requests.</p>';
    }
    private static function metric(int $value,string $label): void {
        echo '<div><strong>'.number_format_i18n($value).'</strong><span>'.esc_html($label).'</span></div>';
    }
    private static function item(array $item): void {
        $rule=$item['rule'];
        echo '<article class="hvacb-journey-item"><div class="hvacb-journey-item-head"><div>';
        echo '<strong>'.esc_html($item['benefit']).'</strong>';
        echo '<small>'.esc_html($item['source']).' · '.esc_html($item['condition']).'</small>';
        echo '</div><span class="hvacb-journey-pill '.($item['status']==='Enabled'?'is-enabled':'is-draft').'">'.esc_html($item['status']).'</span></div>';
        echo '<p>'.esc_html($item['timing']).' · '.esc_html($item['expiry']).'</p>';
        if(!empty($rule['include'])||!empty($rule['exclude'])) { echo '<small class="hvacb-journey-scoped">Service restrictions apply</small>';
        }
        echo '<a class="hvacb-journey-edit" href="'.esc_url(LoyaltyRewardPresenter::edit_url($rule)).'">View and edit</a></article>';
    }
    private static function support(string $title,string $copy,string $status,string $tab): void {
        echo '<div class="hvacb-journey-support"><div><strong>'.esc_html($title).'</strong><span>'.esc_html($status).'</span></div>';
        echo '<p>'.esc_html($copy).'</p><a href="'.esc_url(add_query_arg(array('page'=>RewardsHubPage::PAGE,'tab'=>$tab),admin_url('admin.php'))).'">Manage settings</a></div>';
    }
}
