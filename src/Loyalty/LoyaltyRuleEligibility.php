<?php
namespace HVACB\Loyalty;
defined('ABSPATH') || exit;

/**
 * Shared pure numeric gates for completed/paid unified reward rules.
 * Used both by the production award worker and the no-write scenario preview.
 * Service/identity/history/payment checks remain in their authoritative owners.
 */
final class LoyaltyRuleEligibility {
    public static function reason(array $rule,int $eligible_paid_minor,int $visits=0): string {
        if ($eligible_paid_minor<1) { return 'The booking must have a positive eligible paid amount';
        }
        if ($eligible_paid_minor<(int)($rule['min_paid_minor']??0)) {
            return 'Below the configured paid-spending threshold';
        }
        if(in_array((string)($rule['trigger']??''),array('visit','service_visits'),true)) {
            $starting=max(1,(int)($rule['visit']??1));
            $repeat=max(0,(int)($rule['every']??0));
            if($visits<$starting||
                ($visits!==$starting&&($repeat<1||($visits-$starting)%$repeat!==0))) {
                return 'Not a configured qualifying visit';
            }
        }
        return '';
    }
    public static function qualifies(array $rule,int $eligible_paid_minor,int $visits=0): bool {
        return ''===self::reason($rule,$eligible_paid_minor,$visits);
    }
}
