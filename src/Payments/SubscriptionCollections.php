<?php
namespace HVACB\Payments;
defined( 'ABSPATH' ) || exit;

/** Read-only FluentCart renewal invoice view; native orders are authoritative. */
final class SubscriptionCollections {
    public static function pending( int $limit = 60 ): array {
        $order_model = '\FluentCart\App\Models\Order';
        $subscription_model = '\FluentCart\App\Models\Subscription';
        if ( ! class_exists( $order_model ) || ! class_exists( $subscription_model ) ) { return array();
        }
        $orders = $order_model::query()->where( 'type', 'renewal' )
            ->whereIn( 'payment_status', array( 'pending', 'partially_paid', 'scheduled', 'authorized' ) )
            ->orderBy( 'id', 'desc' )->limit( min( 100, max( 1, $limit ) ) )->get();
        $rows = array();
        foreach ( $orders as $invoice ) {
            $balance = max( 0, (int) $invoice->total_amount - (int) $invoice->total_paid );
            if ( $balance < 1 || (int) $invoice->parent_id < 1 ) { continue;
            }
            $subscription = $subscription_model::query()->where( 'parent_order_id', (int) $invoice->parent_id )->first();
            if ( ! $subscription ) { continue;
            }
            $customer = $invoice->customer;
            $rows[] = array(
                'invoice_id' => (int) $invoice->id,
                'subscription_id' => (int) $subscription->id,
                'customer' => (string) ( $customer ? $customer->email : '' ),
                'item_name' => (string) $subscription->item_name,
                'method' => (string) $subscription->getMeta( 'hvacb_manual_payment_choice', '' ),
                'collection_method' => (string) $subscription->collection_method,
                'subscription_status' => (string) $subscription->status,
                'balance' => $balance,
                'currency' => (string) $invoice->currency,
                'status' => (string) $invoice->payment_status,
            );
        }
        return $rows;
    }
    /** Only owner/manager finance role may attest receipts for renewal invoices. */
    public static function permitted( int $user_id ): bool {
        $user = $user_id ? get_userdata( $user_id ) : null;
        return $user && user_can( $user, 'hvacb_manage_payments' ) &&
            ! in_array( 'hvacb_staff', (array) $user->roles, true );
    }

    public static function record( int $invoice_id, int $amount_minor, string $method, string $reference, int $actor ) {
        if ( ! self::permitted( $actor ) ) { return new \WP_Error( 'forbidden', 'Finance permission is required.' );
        }
        if ( $invoice_id < 1 || $amount_minor < 1 ||
            ! in_array( $method, array( 'upi_manual', 'bank_transfer', 'offline_payment', 'other' ), true ) ||
            ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{5,79}$/D', $reference ) ) {
            return new \WP_Error( 'invalid_receipt', 'Provide a valid payment method, amount and unique receipt reference of 6–80 characters.' );
        }
        global $wpdb;
        $lock = substr( $wpdb->prefix . 'hvacb_renewal_receipt_' . $invoice_id, 0, 64 );
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
            return new \WP_Error( 'payment_busy', 'Another renewal update is in progress.' );
        }
        try {
            $order_model = '\FluentCart\App\Models\Order';
            $sub_model = '\FluentCart\App\Models\Subscription';
            $tx_model = '\FluentCart\App\Models\OrderTransaction';
            if ( ! class_exists( $order_model ) || ! class_exists( $sub_model ) || ! class_exists( $tx_model ) ) {
                return new \WP_Error( 'fluentcart_missing', 'The store is not available.' );
            }
            $order = $order_model::query()->find( $invoice_id );
            if ( ! $order || 'renewal' !== (string) $order->type || (int) $order->parent_id < 1 ||
                ! in_array( (string) $order->payment_status, array( 'pending', 'partially_paid' ), true ) ||
                (int) ( $order->total_refund ?? 0 ) > 0 ) {
                return new \WP_Error( 'renewal_review', 'This renewal is not available for manual receipt.' );
            }
            $sub = $sub_model::query()->where( 'parent_order_id', (int) $order->parent_id )->first();
            if ( ! $sub || 'manual' !== (string) $sub->collection_method ||
                in_array( (string) $sub->status, array( 'canceled', 'completed', 'paused', 'expired' ), true ) ) {
                return new \WP_Error( 'not_manual_subscription', 'The subscription needs review in Orders.' );
            }
            $due = max( 0, (int) $order->total_amount - (int) $order->total_paid );
            if ( $amount_minor !== $due || $due < 1 ) {
                return new \WP_Error( 'balance_changed', 'The outstanding balance has changed.' );
            }
            $vendor = 'hvacb-' . sanitize_key( 'renewal-' . $invoice_id . '-' . $reference );
            if ( $tx_model::query()->where( 'order_id', $invoice_id )->where( 'vendor_charge_id', $vendor )->first() ) {
                return new \WP_Error( 'duplicate_receipt', 'This receipt was already recorded on the renewal.' );
            }
            try {
                $tx_id = ( new \HVACB\Commerce\PaymentWriter() )->record(
                    $invoice_id, $amount_minor, $method, 'renewal-' . $invoice_id . '-' . $reference );
            } catch ( \HVACB\Commerce\OrderException $error ) {
                return new \WP_Error( $error->error_code(), 'The store could not record this receipt. Review the native invoice.' );
            }
            $sub->addLog( 'Manual renewal receipt verified',
                'Authorized finance user #' . $actor . ' recorded receipt on renewal invoice #' . $invoice_id . ', transaction #' . (int) $tx_id . '.', 'info' );
            return true;
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

}
