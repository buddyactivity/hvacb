<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure guardrails for native subscription benefits. Never create visits for unpaid cycles. */
final class SubscriptionBenefitRules {
    public static function paid( array $order ): bool {
        $total = (int) ( $order['total'] ?? 0 );
        $received = (int) ( $order['paid'] ?? 0 );
        $refund = (int) ( $order['refunded'] ?? 0 );
        return $total > 0 && $received >= $total && $refund === 0 &&
            'paid' === (string) ( $order['status'] ?? '' ) &&
            '' !== trim( (string) ( $order['currency'] ?? '' ) );
    }

    public static function recurring( array $plan, string $phase, bool $first_paid_cycle = false ): bool {
        if ( 'initial' === $phase ) { return true;
        }
        return 'renewal' === $phase && ( $first_paid_cycle ||
            'each_paid_cycle' === (string) ( $plan['subscription_benefits'] ?? 'initial_only' ) );
    }

    /**
     * Native next_billing_date is the EXCLUSIVE upper bound.
     * Service-plan end dates are inclusive. The earlier date always wins.
     */
    public static function end_date( string $granted, ?string $plan_end, string $next_billing ): ?string {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $next_billing ) ) { return null;
        }
        $next = strtotime( $next_billing . ' UTC' );
        if ( ! $next ) { return null;
        }
        $native_end = gmdate( 'Y-m-d', $next - 1 );
        if ( $native_end < $granted ) { return null;
        }
        return $plan_end && $plan_end < $native_end ? $plan_end : $native_end;
    }

    /** Unique grant key for one paid invoice, subscription and plan, never the callback itself. */
    public static function key( int $subscription, int $order, int $plan ): string {
        return EntitlementRules::key( 'subgrant', $subscription, $order, $plan );
    }
}
