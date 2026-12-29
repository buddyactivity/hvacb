<?php
namespace HVACB\Plans;

use HVACB\Booking\BookingRepository;
use HVACB\Commerce\OrderLinkStore;
use HVACB\Growth\CustomerDirectory;

defined( 'ABSPATH' ) || exit;

/**
 * S5.3: native FluentCart paid invoice -> optional service-plan period.
 * This class never creates bills, charges, subscriptions, or alternative money
 * records. One settled parent/renewal order is one possible entitlement grant.
 */
final class SubscriptionBenefits {
    const SWEEP_LIMIT = 100;

    public static function register(): void {
        add_action( 'fluent_cart/subscription_activated', array( __CLASS__, 'activated' ), 50 );
        add_action( 'fluent_cart/subscription_renewed', array( __CLASS__, 'renewed' ), 80 );
        foreach ( array( 'fluent_cart/subscription_canceled', 'fluent_cart/subscription_paused',
            'fluent_cart/subscription_resumed' ) as $hook ) {
            add_action( $hook, array( __CLASS__, 'state_changed' ), 85 );
        }
        add_action( 'fluent_cart/renewal_paid', array( __CLASS__, 'paid_renewal' ), 95 );
        add_action( 'fluent_cart/order_refunded', array( __CLASS__, 'refunded' ), 90 );
        add_action( PlanGrants::DAILY, array( __CLASS__, 'reconcile_recent' ), 30 );
    }

    /** Return true if the initial FluentCart order belongs to a native subscription. */
    public static function initial_or_regular( int $booking_id, int $order_id, int $paid_minor ): void {
        $subscription = self::by_parent( $order_id );
        if ( $subscription ) {
            self::grant( $subscription, self::order( $order_id ), 'initial', $booking_id );
        } else {
            $order = self::order( $order_id );
            if ( $order ) {
                // A subscription item whose native Subscription record is
                // missing must never be silently granted as a one-time plan.
                foreach ( $order->order_items as $line ) {
                    if ( 'subscription' === (string) ( $line->payment_type ?? '' ) ) { return;
                    }
                }
            }
            PlanService::grant_for_booking( $booking_id, $paid_minor );
        }
    }

    public static function activated( $data ): void {
        if ( ! is_array( $data ) || ! is_object( $data['subscription'] ?? null ) ) { return;
        }
        $sub = $data['subscription'];
        self::grant( $sub, self::order( (int) $sub->parent_order_id ), 'initial' );
    }

    public static function renewed( $data ): void {
        if ( ! is_array( $data ) || ! is_object( $data['subscription'] ?? null ) ||
            ! is_object( $data['order'] ?? null ) ) { return;
        }
        self::grant( $data['subscription'], $data['order'], 'renewal' );
    }

    /** Native manual/system renewal can reach completed/EOT without SubscriptionRenewed. */
    public static function paid_renewal( $data ): void {
        if ( ! is_array( $data ) || ! is_object( $data['order'] ?? null ) ) { return;
        }
        $order = $data['order'];
        if ( 'renewal' !== (string) $order->type ) { return;
        }
        self::grant( self::by_parent( (int) $order->parent_id ), $order, 'renewal' );
    }

    /**
     * A native cancellation/pause/resume can change future benefit eligibility
     * but must NOT revoke visits from an already-paid, unexpired cycle.
     * Update the existing CRM plan summary, without modifying FluentCart.
     */
    public static function state_changed( $event ): void {
        $sub = is_array( $event ) ? ( $event['subscription'] ?? null ) : null;
        if ( ! is_object( $sub ) || (int) ( $sub->id ?? 0 ) < 1 ) { return;
        }
        $prefix = 'subgrant:' . (int) $sub->id . ':';
        foreach ( EntitlementStore::by_grant_prefix( $prefix ) as $entitlement ) {
            // PlanService's native paid_until_utc guard still controls usage.
            // No refunds, negative credits or subscription status writes here.
            PlanCrm::on_change( (int) $entitlement['id'] );
        }
    }

    private static function order( int $id ) {
        $model = '\FluentCart\App\Models\Order';
        return $id && class_exists( $model ) ? $model::query()->find( $id ) : null;
    }

    private static function by_parent( int $id ) {
        $model = '\FluentCart\App\Models\Subscription';
        return $id && class_exists( $model )
            ? $model::query()->where( 'parent_order_id', $id )->first() : null;
    }

    /**
     * No benefit during free trials, signup-fee-only trials, pending payments,
     * refunded invoices, or beyond the native next billing date.
     * Return the new entitlement ids, not fake subscription status.
     */
    public static function grant( $sub, $order, string $phase, int $expected_booking_id = 0 ): array {
        if ( ! PlanService::enabled() || ! is_object( $sub ) || ! is_object( $order ) ) { return array();
        }
        $sub_id = (int) ( $sub->id ?? 0 );
        $parent = (int) ( $sub->parent_order_id ?? 0 );
        $invoice_id = (int) ( $order->id ?? 0 );
        if ( ! $sub_id || ! $parent || ! $invoice_id ||
            ( 'initial' === $phase && ( $invoice_id !== $parent || 'renewal' === (string) $order->type ) ) ||
            ( 'renewal' === $phase && ( 'renewal' !== (string) $order->type || (int) $order->parent_id !== $parent ) ) ) {
            return array();
        }
        $is_paid = SubscriptionBenefitRules::paid( array(
            'total' => $order->total_amount, 'paid' => $order->total_paid,
            'refunded' => $order->total_refund, 'status' => $order->payment_status,
            'currency' => $order->currency,
        ) );
        if ( ! $is_paid ) { return array();
        }
        $status = (string) $sub->status;
        if ( ! in_array( $status, array( 'active', 'trialing', 'completed', 'expiring' ), true ) ) { return array();
        }
        if ( ! empty( $sub->trial_ends_at ) && strtotime( (string) $sub->trial_ends_at . ' UTC' ) > time() ) { return array();
        }
        // FluentCart offsets signup-fee-only trials from bill_count. Do
        // not mistake a paid setup fee for the first paid service period.
        if ( 'initial' === $phase && ( (int) ( $sub->bill_count ?? 0 ) < 1 || (int) ( $sub->trial_days ?? 0 ) > 0 ) ) { return array();
        }
        $link = ( new OrderLinkStore() )->by_order_id( $parent );
        $booking_id = (int) ( $link['booking_id'] ?? 0 );
        if ( ! $booking_id || ( $expected_booking_id && $booking_id !== $expected_booking_id ) ) { return array();
        }
        $booking = ( new BookingRepository() )->find( $booking_id );
        if ( ! $booking || 'success' !== (string) $booking['status'] || ! empty( $booking['is_test'] ) ||
            ! is_email( (string) ( $booking['customer_email'] ?? '' ) ) ) { return array();
        }
        $customer = $order->customer;
        if ( ! $customer || 0 !== strcasecmp( (string) $customer->email, (string) $booking['customer_email'] ) ) { return array();
        }

        $start = PlanService::today();
        $paid_until = (string) ( $sub->next_billing_date ?? '' );
        if ( '' === $paid_until && 'completed' === $status ) {
            // Native finite-term completion clears next_billing_date after
            // the final payment. Derive only this last paid cycle window using
            // FluentCart's native interval helper, never a new billing engine.
            $anchor = 'renewal' === $phase ? (string) $order->getMeta( 'due_date', '' ) : (string) $order->created_at;
            $transaction_model = '\FluentCart\App\Models\OrderTransaction';
            if ( class_exists( $transaction_model ) ) {
                $receipt = $transaction_model::query()->where( 'order_id', $invoice_id )
                    ->where( 'status', 'succeeded' )->where( 'transaction_type', 'charge' )
                    ->orderBy( 'id', 'desc' )->first();
                $paid_at = $receipt ? (string) $receipt->created_at : '';
                if ( $paid_at && ( ! $anchor || strtotime( $paid_at . ' UTC' ) > strtotime( $anchor . ' UTC' ) ) ) {
                    $anchor = $paid_at;
                }
            }
            try {
                $helper = '\FluentCart\App\Services\Payments\SubscriptionHelper';
                if ( class_exists( $helper ) && $anchor ) {
                    $end_ts = $helper::addBillingInterval( $anchor, (string) $sub->billing_interval, $helper::getBillingSchedule( $sub ) );
                    $paid_until = $end_ts ? gmdate( 'Y-m-d H:i:s', (int) $end_ts ) : '';
                }
            } catch ( \Throwable $error ) { $paid_until = ''; }
        }
        $plans = PlanStore::granted_by( (int) $sub->product_id );
        if ( ! $plans ) { return array();
        }
        $keys = array();
        // Admin-order trial signup fees might be counted differently by
        // FluentCart than gateway checkout. A trial's first paid renewal is
        // its first eligibility for visits; ledger history proves once-only.
        $first_paid_renewal = 'renewal' === $phase &&
            ( 1 === (int) ( $sub->bill_count ?? 0 ) || (int) ( $sub->trial_days ?? 0 ) > 0 );
        foreach ( $plans as $plan ) {
            if ( SubscriptionBenefitRules::recurring( $plan, $phase, $first_paid_renewal ) ) {
                $keys[] = array( $plan, SubscriptionBenefitRules::key( $sub_id, $invoice_id, (int) $plan['id'] ) );
            }
        }
        if ( ! $keys ) { return array();
        }
        global $wpdb;
        $lock = substr( $wpdb->prefix . 'hvacb_sub_benefits_' . $sub_id, 0, 64 );
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) { return array();
        }
        $made = array();
        try {
            foreach ( $keys as $entry ) {
                $plan = $entry[0]; $key = $entry[1];
                if ( EntitlementStore::has_key( $key ) ) { continue;
                }
                // The first genuinely paid cycle may be a renewal after a free
                // trial. Never grant that initial-only benefit twice, even if
                // a different invoice/event is replayed later.
                if ( $first_paid_renewal && 'initial_only' === (string) ( $plan['subscription_benefits'] ?? 'initial_only' ) ) {
                    $already = EntitlementStore::by_grant_prefix( 'subgrant:' . $sub_id . ':' );
                    foreach ( $already as $previous ) {
                        if ( (int) $previous['plan_id'] === (int) $plan['id'] ) { continue 2;
                        }
                    }
                    foreach ( EntitlementStore::for_source( $booking_id ) as $previous ) {
                        if ( (int) $previous['plan_id'] === (int) $plan['id'] ) { continue 2;
                        }
                    }
                }
                // Upgrades may already have a first-cycle grant from the previous
                // generic booking logic. Do not grant the same plan twice.
                if ( 'initial' === $phase ) {
                    $previous = EntitlementStore::for_source( $booking_id );
                    $found = false;
                    foreach ( $previous as $existing ) {
                        if ( (int) $existing['plan_id'] === (int) $plan['id'] ) { $found = true; break; }
                    }
                    if ( $found ) { continue;
                    }
                }
                $planned = PlanRules::expiry( $start, $plan['validity_mode'], $plan['validity_value'] );
                $end = SubscriptionBenefitRules::end_date( $start, $planned, $paid_until );
                if ( ! $end ) { continue;
                }
                $snapshot = PlanRules::snapshot( $plan );
                $snapshot['start_mode'] = 'on_grant';
                $snapshot['subscription_id'] = $sub_id;
                $snapshot['native_order_id'] = $invoice_id;
                $snapshot['paid_through'] = $end;
                $snapshot['paid_until_utc'] = $paid_until;
                $units = (int) $plan['quantity'] * max( 1, (int) ( $sub->quantity ?? 1 ) );
                $user = (int) ( new CustomerDirectory() )->user_id_for_email( $booking['customer_email'] );
                $id = EntitlementStore::create( array(
                    'plan_id' => (int) $plan['id'],
                    'customer_email' => strtolower( (string) $booking['customer_email'] ),
                    'customer_phone' => (string) $booking['customer_phone'],
                    'customer_name' => (string) $booking['customer_name'],
                    'crm_contact_id' => (int) ( $booking['crm_contact_id'] ?? 0 ),
                    'wp_user_id' => $user,
                    'source_booking_id' => 'initial' === $phase ? $booking_id : null,
                    'granted_units' => $units,
                    'starts_on' => $start,
                    'expires_on' => $end,
                    'status' => 'active',
                    'snapshot' => wp_json_encode( $snapshot ),
                    'amount_paid_minor' => (int) $order->total_paid,
                ) );
                if ( ! $id ) { continue;
                }
                if ( ! EntitlementStore::add( $id, $units, 'grant', $key,
                    'initial' === $phase ? $booking_id : null,
                    'Subscription #' . $sub_id . ', paid ' . $phase . ' order #' . $invoice_id ) ) {
                    EntitlementStore::update( $id, array( 'status' => 'cancelled' ) );
                    continue;
                }
                $made[] = $id;
                if ( 'initial' === $phase ) {
                    do_action( 'hvacb_plan_granted', $id, $booking_id );
                } else {
                    // CRM sync yes; do not emit another 'plan activated' email
                    // for every native renewal already announced by FluentCart.
                    do_action( 'hvacb_plan_renewal_granted', $id, $invoice_id, $sub_id );
                }
            }
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
        return $made;
    }

    /** Bounded reconciliation for missed native lifecycle events; no money writes. */
    public static function reconcile_recent(): int {
        if ( ! PlanService::enabled() ) { return 0;
        }
        $model = '\FluentCart\App\Models\Order';
        if ( ! class_exists( $model ) ) { return 0;
        }
        $count = 0;
        foreach ( $model::query()->where( 'type', 'renewal' )->where( 'payment_status', 'paid' )
            ->orderBy( 'id', 'desc' )->limit( self::SWEEP_LIMIT )->get() as $order ) {
            $count += count( self::grant( self::by_parent( (int) $order->parent_id ), $order, 'renewal' ) );
        }
        // The initial status callback may arrive before the booking/order
        // link is READY; recover missed paid first-cycle grants as well.
        $subs = '\FluentCart\App\Models\Subscription';
        if ( class_exists( $subs ) ) {
            foreach ( $subs::query()->whereIn( 'status', array( 'active', 'trialing', 'completed', 'expiring' ) )
                ->orderBy( 'id', 'desc' )->limit( self::SWEEP_LIMIT )->get() as $sub ) {
                $count += count( self::grant( $sub, self::order( (int) $sub->parent_order_id ), 'initial' ) );
            }
        }
        return $count;
    }

    /** Refund/cancellation never automatically confiscates already-used visits. */
    public static function refunded( $event ): void {
        $order = is_array( $event ) ? ( $event['order'] ?? null ) : ( is_object( $event ) ? ( $event->order ?? $event ) : null );
        if ( ! is_object( $order ) || 'renewal' !== (string) $order->type ) { return;
        }
        $sub = self::by_parent( (int) $order->parent_id );
        if ( ! $sub || (int) ( $order->total_refund ?? 0 ) <= 0 ) { return;
        }
        $prefix = 'subgrant:' . (int) $sub->id . ':' . (int) $order->id . ':';
        $entitlements = EntitlementStore::by_grant_prefix( $prefix );
        if ( ! $entitlements ) { return;
        }
        $link = ( new OrderLinkStore() )->by_order_id( (int) $sub->parent_order_id );
        $booking_id = (int) ( $link['booking_id'] ?? 0 );
        foreach ( $entitlements as $ent ) {
            if ( (int) $order->total_refund < (int) $order->total_paid || EntitlementStore::has_use( $ent['id'] ) ) {
                if ( $booking_id ) { do_action( 'hvacb_needs_decision', $booking_id, 'subscription_renewal_refund_benefits_review' );
                }
                continue;
            }
            $key = EntitlementRules::key( 'subrefund', (int) $sub->id, (int) $order->id, (int) $ent['id'] );
            if ( EntitlementStore::has_key( $key ) ) { continue;
            }
            $left = EntitlementStore::balance( $ent['id'] );
            if ( EntitlementStore::add( $ent['id'], -max( 0, $left ), 'adjust', $key, null, 'Fully refunded native renewal order #' . (int) $order->id ) ) {
                EntitlementStore::update( $ent['id'], array( 'status' => 'cancelled' ) );
                do_action( 'hvacb_plan_withdrawn', (int) $ent['id'] );
            }
        }
    }
}
