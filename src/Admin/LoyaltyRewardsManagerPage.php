<?php
namespace HVACB\Admin;
defined('ABSPATH') || exit;

/** Clear grouped management, reusing the existing guarded rule CRUD forms. */
final class LoyaltyRewardsManagerPage {
    public static function render(array $items): void {
        $counts=LoyaltyRewardPresenter::status_count($items);
        $filter=sanitize_key((string)($_GET['status']??'all'));
        if(!in_array($filter,array('all','enabled','draft','archived'),true)) { $filter='all';
        }
        $editing=sanitize_key((string)($_GET['edit']??''));
        $create=!empty($_GET['new']);
        echo '<div class="hvacb-journey-heading"><div><h2>All Rewards</h2>';
        echo '<p>Related rewards are kept together. Edit, enable or retire individual rules without changing other programs.</p></div>';
        echo '<a class="button button-primary" href="'.esc_url(add_query_arg('new','1',LoyaltyRewardPresenter::base_url('rules'))).'">+ Create a custom reward</a></div>';
        if($editing||$create) { self::editor($editing,$create);
        }
        echo '<nav class="hvacb-rewards-filters" aria-label="Filter reward status">';
        foreach(array('all'=>'All','enabled'=>'Enabled','draft'=>'Drafts','archived'=>'Archived') as $key=>$title) {
            echo '<a class="'.($filter===$key?'is-current':'').'" href="'.esc_url(add_query_arg('status',$key,LoyaltyRewardPresenter::base_url('rules'))).'">'.
                esc_html($title).' <span>'.(int)$counts[$key].'</span></a>';
        }
        echo '</nav>';
        if($counts['all']===0) {
            echo '<p class="hvacb-journey-note">No reward rules saved. Create one above or explore the Preset Library.</p>';
            return;
        }
        $groups=array();$names=array();
        foreach($items as $item) {
            if($filter!=='all'&&strtolower($item['status'])!==$filter) { continue;
            }
            $key=$item['source_key'];
            $groups[$key][]=$item;
            $names[$key]=$item['source'];
        }
        if(!$groups) {
            echo '<p class="hvacb-journey-note">No rewards match the selected status.</p>';
            return;
        }
        foreach($groups as $key=>$list) {
            usort($list,static function($a,$b) {
                $a=$a['rule'];$b=$b['rule'];
                $rank=static function($r) {
                    if($r['trigger']==='first_booking') { return 0;
                    }
                    if($r['trigger']==='visit'||$r['trigger']==='service_visits') { return 1;
                    }
                    if($r['trigger']==='spend') { return 2;
                    }
                    return 3;
                };
                return $rank($a)<=>$rank($b) ?: (
                    $a['trigger']==='spend' ? $a['min_paid_minor']<=>$b['min_paid_minor'] :
                    $a['visit']<=>$b['visit']
                );
            });
            $enabled=count(array_filter($list,static function($item){return $item['status']==='Enabled';}));
            echo '<section class="hvacb-reward-group">';
            echo '<div class="hvacb-reward-group-head"><div><h3>'.esc_html($names[$key]).'</h3><p>'.
                count($list).' rules · '.$enabled.' enabled in this view</p></div>';
            if($key!=='custom') { echo '<a class="button" href="'.esc_url(add_query_arg(array('page'=>RewardsHubPage::PAGE,'tab'=>'presets','preset'=>$key),admin_url('admin.php'))).'">View preset</a>';
            }
            echo '</div><div class="hvacb-reward-group-rows">';
            foreach($list as $item) { self::rule($item);
            }
            echo '</div></section>';
        }
        echo '<p class="description">Note: two different reward groups can both qualify on a booking. Within one spending tier group, only the highest qualified tier is awarded. Draft rules do not issue rewards.</p>';
    }

    private static function editor(string $editing,bool $create): void {
        ob_start();
        LoyaltyUnifiedPage::offers(); // Native form, service selections, validation preview, and JS.
        $all=(string)ob_get_clean();
        $start=strpos($all,'<details id="hvacb-create-unified-offer"');
        $end=$start===false?false:strpos($all,'</script>',$start);
        if($start===false||$end===false) {
            echo '<div class="notice notice-error"><p>Reward editor is temporarily unavailable. No changes were made.</p></div>';
            return;
        }
        $editor=substr($all,$start,$end+strlen('</script>')-$start);
        if($create&&!$editing) { $editor=str_replace('<details id="hvacb-create-unified-offer"','<details open id="hvacb-create-unified-offer"',$editor);
        }
        $editor=str_replace('Give this offer a name','Name this reward',$editor);
        $editor=str_replace('When should they earn it?','When does the customer qualify?',$editor);
        $editor=str_replace('Limits and expiry','How often and for how long?',$editor);
        $editor=str_replace('For points, use the expiry settings under Program.','For points, use expiry settings under Core Settings.',$editor);
        $editor=str_replace('Create a reward rule','Create a custom reward',$editor);
        $editor=str_replace('Cancel editing and return to offers','Back to My Rewards',$editor);
        echo '<div class="hvacb-reward-editor-wrap">';
        echo '<p class="description">Step 1: customer benefit · Step 2: qualifying action · Step 3: eligibility, delivery and expiry. The customer preview updates as you edit. Existing awards retain their issued terms.</p>';
        echo $editor;
        echo '</div>';
    }

    private static function rule(array $item): void {
        $r=$item['rule'];$status=$item['status'];
        echo '<article class="hvacb-reward-rule-row"><div class="hvacb-reward-rule-main"><div><strong>'.esc_html($item['name']).'</strong>';
        echo '<p class="hvacb-reward-benefit">'.esc_html($item['benefit']).'</p>';
        echo '<small>'.esc_html($item['condition']).' · '.esc_html($item['timing']).'</small>';
        echo '<small>'.esc_html($item['expiry']).'</small></div>';
        echo '<span class="hvacb-journey-pill '.($status==='Enabled'?'is-enabled':'is-draft').'">'.esc_html($status).'</span></div>';
        if($status!=='Archived') {
            echo '<div class="hvacb-reward-row-actions">';
            echo '<a class="button" href="'.esc_url(LoyaltyRewardPresenter::edit_url($r)).'">Edit details</a>';
            self::form('duplicate_offer','Duplicate',$r);
            self::form('toggle_rule',$status==='Enabled'?'Pause':'Enable',$r,$status==='Enabled'?'0':'1');
            self::form('delete_offer','Delete',$r,null,true);
            echo '</div>';
        } else {
            echo '<p class="description">Archived: future awards stopped; previously issued benefits retain their original terms.</p>';
        }
        echo '</article>';
    }

    private static function form(string $action,string $label,array $rule,?string $enabled=null,bool $delete=false): void {
        echo '<form method="post" class="hvacb-reward-inline-form"'.
            ($delete?' onsubmit="return confirm(\'Remove this reward rule? Previously issued rewards are preserved.\')"':'').'>';
        wp_nonce_field(LoyaltyUnifiedPage::NONCE,'unified_nonce');
        echo '<input type="hidden" name="unified_action" value="'.esc_attr($action).'">';
        echo '<input type="hidden" name="rule_id" value="'.esc_attr($rule['id']).'">';
        echo '<input type="hidden" name="rule_version" value="'.(int)$rule['version'].'">';
        if($enabled!==null) { echo '<input type="hidden" name="rule_enabled" value="'.esc_attr($enabled).'">';
        }
        if($delete) { echo '<input type="hidden" name="confirm_delete" value="1">';
        }
        echo '<button class="button '.($label==='Enable'?'button-primary':($delete?'hvacb-link-delete':'')).'" type="submit">'.esc_html($label).'</button></form>';
    }
}
