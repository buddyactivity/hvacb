<?php
namespace HVACB\Admin;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\PointsMath;
use HVACB\Support\Currency;
defined('ABSPATH') || exit;

/** A read-only planning scenario, NOT a checkout quote or award executor. */
final class LoyaltyBookingPreviewPage {
    public static function evaluate(array $items,int $amount_minor,int $visit,int $service_id): array {
        $sorted=$items;
        usort($sorted,static function($a,$b) {
            $ra=$a['rule'];$rb=$b['rule'];
            if($ra['trigger']==='spend'&&$rb['trigger']==='spend') {
                return $rb['min_paid_minor']<=>$ra['min_paid_minor'];
            }
            if($ra['trigger']==='spend') { return -1;
            }
            if($rb['trigger']==='spend') { return 1;
            }
            return strcmp($ra['id'],$rb['id']);
        });
        $out=array('configured'=>array(),'draft'=>array(),'excluded'=>array());
        $chosen=array('configured'=>array(),'draft'=>array());
        foreach($sorted as $item) {
            $r=$item['rule'];$status=$item['status'];
            if($status==='Archived') { continue;
            }
            $reason='';
            // Reuse the same pure numeric predicates as the real award engine.
            // The first-booking checkout gift has a distinct STRICT > threshold.
            if($r['trigger']==='first_booking') {
                if($visit!==1) { $reason='First booking only';
                } elseif(!\HVACB\Loyalty\FirstBookingOffer::above_threshold($amount_minor,(int)$r['min_paid_minor'])) {
                    $reason='First booking must strictly exceed the threshold';
                }
            } else {
                $reason=\HVACB\Loyalty\LoyaltyRuleEligibility::reason($r,$amount_minor,$visit);
            }
            $includes=(array)$r['include'];$excludes=(array)$r['exclude'];
            if(!$reason&&($includes||$excludes)) {
                if($service_id<=0) { $reason='Select a service to check service restrictions';
                } elseif($includes&&!in_array($service_id,$includes,true)) { $reason='Service is not included';
                } elseif(in_array($service_id,$excludes,true)) { $reason='Service is excluded';
                }
            }
            if(!$reason&&$r['trigger']==='service_visits'&&!$includes) {
                $reason='Service-visit rule is missing included services';
            }
            if(!$reason&&$r['trigger']==='first_booking') {
                if($item['reward']===null||($item['reward']['type']??'')!=='free_addon') {
                    $reason='Complimentary service is not configured';
                }
            }
            $kind=$status==='Enabled'?'configured':'draft';
            $tier=$r['trigger']==='spend'?(string)($r['tier_group']??''):'';
            if(!$reason&&$tier&&isset($chosen[$kind][$tier])) { $reason='Lower tier — a higher eligible tier takes priority';
            }
            if($reason) {
                $out['excluded'][]=array('item'=>$item,'reason'=>$reason);
                continue;
            }
            $out[$kind][]=$item;
            if($tier) { $chosen[$kind][$tier]=true;
            }
        }
        return $out;
    }

    public static function render(array $items): void {
        $services=RewardCatalogueEditor::services();
        $estimate=LoyaltyPresetEstimate::suggest($services);
        $amount=isset($_GET['sample_amount'])?(float)$_GET['sample_amount']:(float)$estimate['amount'];
        $amount=max(0,min(10000000,$amount));
        $visit=isset($_GET['sample_visit'])?absint($_GET['sample_visit']):2;
        $visit=max(1,min(1000,$visit));
        $service=isset($_GET['sample_service'])?absint($_GET['sample_service']):0;
        if($service&&!isset($services[$service])) { $service=0;
        }
        $minor=(int)round($amount*(10**Currency::decimals()));
        $result=self::evaluate($items,$minor,$visit,$service);
        $cfg=RewardsService::configuration();
        $points=0;
        if(RewardsService::enabled()&&$amount>0) {
            if($cfg['earning_mode']==='percentage') {
                $points=PointsMath::earned_percent($minor,0,(float)$cfg['earning_percentage']);
            } else { $points=(int)$cfg['booking_points'];
            }
        }
        echo '<div class="hvacb-journey-heading"><div><h2>Try a Booking</h2>';
        echo '<p>See which saved rules might apply to a fictional booking. This does not place an order or issue a reward.</p></div></div>';
        echo '<div class="hvacb-journey-note"><strong>Planning preview, not a checkout quote</strong>';
        echo '<p>Assumes the example amount is paid, after any discounts and excluding tax, and that the customer completes this visit. Previous visits are assumed to be qualifying completed-and-paid visits. Actual amounts, points, existing vouchers, visit history, identity, prior claims, promotion limits and service eligibility must be verified during a real booking.</p></div>';
        echo '<form method="get" class="hvacb-scenario-form"><input type="hidden" name="page" value="'.esc_attr(RewardsHubPage::PAGE).'"><input type="hidden" name="tab" value="offers"><input type="hidden" name="view" value="simulate">';
        echo '<label>Example net paid amount ('.esc_html(Currency::symbol()).')<input type="number" name="sample_amount" min="0" max="10000000" step="0.01" value="'.esc_attr((string)$amount).'"></label>';
        echo '<label>Customer visit number<input type="number" name="sample_visit" min="1" max="1000" value="'.(int)$visit.'"></label>';
        echo '<label>Example service<select name="sample_service"><option value="0">Service not selected</option>';
        foreach($services as $id=>$product) { echo '<option value="'.(int)$id.'" '.selected($service,(int)$id,false).'>'.esc_html($product['label']).'</option>';
        }
        echo '</select></label><button class="button button-primary" type="submit">Preview rewards</button></form>';
        echo '<div class="hvacb-scenario-facts"><div><small>Base points estimate</small><strong>'.number_format_i18n($points).' points</strong>';
        echo '<p>Uses the native points calculation for the sample net amount. Excludes real checkout discounts, taxes, points restrictions and external filters.</p></div>';
        echo '<div><small>Potential enabled rules</small><strong>'.count($result['configured']).'</strong><p>Subject to settlement, limits and historical eligibility.</p></div>';
        echo '<div><small>Potential draft rules</small><strong>'.count($result['draft']).'</strong><p>Will not issue anything until enabled.</p></div></div>';
        self::section('Potential rewards from enabled rules',$result['configured'],'None of the enabled reward rules match this example.');
        self::section('Prepared drafts that could qualify if enabled',$result['draft'],'No draft rewards match this example.');
        if($result['excluded']) {
            echo '<details class="hvacb-scenario-excluded"><summary>Rules that do not match this example ('.count($result['excluded']).')</summary>';
            foreach($result['excluded'] as $entry) {
                echo '<p><strong>'.esc_html($entry['item']['name']).'</strong> — '.esc_html($entry['reason']).'</p>';
            }
            echo '</details>';
        }
        echo '<p class="description"><strong>Not included in this preview:</strong> redeeming previously earned points or vouchers, voucher stacking, referral attribution, Win-Back eligibility, subscription bookings, and customer-specific history. Those depend on actual customer/order data and must not be inferred from a hypothetical form.</p>';
    }

    private static function section(string $heading,array $items,string $empty): void {
        echo '<section class="hvacb-journey-section"><h3>'.esc_html($heading).'</h3>';
        if(!$items) { echo '<p class="description">'.esc_html($empty).'</p>';
        }
        foreach($items as $item) {
            echo '<div class="hvacb-scenario-result"><div><strong>'.esc_html($item['benefit']).'</strong>';
            echo '<p>'.esc_html($item['condition']).'</p>';
            echo '<small>'.esc_html($item['timing']).' · '.esc_html($item['expiry']).'</small></div>';
            echo '<a href="'.esc_url(LoyaltyRewardPresenter::edit_url($item['rule'])).'">Edit rule</a></div>';
        }
        echo '</section>';
    }
}
