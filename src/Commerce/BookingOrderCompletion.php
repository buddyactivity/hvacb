<?php
namespace HVACB\Commerce;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Native order closeout for confirmed, actually completed work.
 *
 * Full payment alone is NOT a delivered service; service completion alone is NOT
 * a paid order. Physical items require FluentCart fulfillment, never a silent
 * status or stock-column rewrite. All changes use FluentCart's native services.
 */
final class BookingOrderCompletion {
    private static $running = array();
    const SWEEP = 'hvacb_completed_order_sweep';

    public static function register(): void {
        add_action( self::SWEEP, array( __CLASS__, 'sweep' ) );
        if ( ! wp_next_scheduled( self::SWEEP ) ) {
            wp_schedule_event( time() + 300, 'hvacb_five_minutes', self::SWEEP );
        }
        add_action( 'hvacb_booking_completed', array( __CLASS__, 'on_booking' ), 70, 1 );
        add_action( 'hvacb_order_settlement_committed', array( __CLASS__, 'on_settled' ), 70, 1 );
        add_action( 'fluent_cart/order_shipping_status_updated', array( __CLASS__, 'on_shipping' ), 70, 1 );
        add_action( 'fluent_cart/order_shipment_status_changed', array( __CLASS__, 'on_shipping' ), 70, 1 );
    }

    /** Bounded reconciliation for a payment event or fulfilment update lost to a crash.
     * Recent confirmed work only: changing a policy must not silently rewrite
     * years of historical orders.
     */
    public static function sweep(): void {
        global $wpdb;
        $ids = $wpdb->get_col(
            "SELECT b.id FROM {$wpdb->prefix}hvacb_bookings b
             INNER JOIN {$wpdb->prefix}hvacb_order_links l ON l.booking_id=b.id AND l.role='primary'
             INNER JOIN {$wpdb->prefix}fct_orders o ON o.id=l.order_id
             WHERE b.status='success' AND b.is_test=0 AND b.is_enquiry=0
               AND b.fulfilment_status='completed' AND b.completed_at >= (UTC_TIMESTAMP() - INTERVAL 7 DAY)
               AND l.state IN ('created','ready') AND o.type='payment'
               AND o.payment_status='paid' AND o.status IN ('processing','on-hold','on_hold')
               AND o.total_refund=0
             ORDER BY b.completed_at DESC LIMIT 40"
        );
        foreach ( (array) $ids as $id ) { self::sync( (int) $id );
        }
    }

    public static function on_booking( $booking ): void {
        if ( is_array( $booking ) && ! empty( $booking['id'] ) ) { self::sync( (int) $booking['id'] );
        }
    }

    public static function on_settled( $booking_id ): void {
        self::sync( (int) $booking_id );
    }

    public static function on_shipping( $payload ): void {
        $order = is_array( $payload ) ? ( $payload['order'] ?? null ) : null;
        $id = is_object( $order ) ? (int) ( $order->id ?? 0 ) : 0;
        if ( ! $id ) { return;
        }
        $link = ( new OrderLinkStore() )->by_order_id( $id );
        if ( $link ) { self::sync( (int) $link['booking_id'] );
        }
    }

    public static function sync( int $booking_id ): void {
        if ( $booking_id < 1 || isset( self::$running[ $booking_id ] ) ) { return;
        }
        $settings = OrderCompletionPolicy::settings();
        // Closing the order is optional; recording delivered parts is decided separately.
        $close_order = ! empty( $settings['complete_paid_orders'] );
        $parts_mode = (string) $settings['parts_delivery'];
        if ( ! $close_order && 'manual' === $parts_mode ) { return;
        }
        if ( ! class_exists( '\FluentCart\App\Models\Order' )
            || ! class_exists( '\FluentCart\App\Services\ShipmentService' )
            || ! class_exists( '\FluentCart\App\Helpers\StatusHelper' ) ) { return;
        }

        self::$running[ $booking_id ] = true;
        try {
            $repo = new BookingRepository();
            $booking = $repo->find( $booking_id );
            if ( ! $booking || 'success' !== (string) $booking['status'] || ! empty( $booking['is_test'] )
                || ! empty( $booking['is_enquiry'] ) || 'completed' !== (string) $booking['fulfilment_status']
                || 'confirmed' !== (string) $booking['confirmation_status'] ) { return;
            }

            $link = $repo->order_link( $booking_id );
            $order_id = (int) ( $link['order_id'] ?? 0 );
            if ( ! $order_id || ! in_array( (string) ( $link['state'] ?? '' ), array( 'created', 'ready' ), true ) ) { return;
            }
            $order = \FluentCart\App\Models\Order::query()->find( $order_id );
            if ( ! $order || 'payment' !== (string) $order->type
                || in_array( (string) $order->status, array( 'completed', 'cancelled', 'canceled', 'failed', 'refunded' ), true )
                || (int) $order->total_refund > 0 ) { return;
            }

            $shipping = \FluentCart\App\Services\ShipmentService::class;
            $physical = $shipping::getFulfillmentTotals( $order_id );
            // Only with the owner's explicit policy does completing actual work attest
            // that the physical goods were installed or handed over. With
            // on_complete_paid the parts also wait until the order is fully paid,
            // whichever of completion and payment happens last.
            $fully_paid = 'paid' === (string) $order->payment_status
                && (int) $order->total_amount > 0
                && (int) $order->total_paid >= (int) $order->total_amount
                && 0 === (int) $order->total_refund;
            if ( 'manual' !== $parts_mode
                && ( 'on_complete' === $parts_mode || $fully_paid )
                && (int) $physical['total'] > (int) $physical['fulfilled']
                && ! in_array( (string) $order->shipping_status, array( 'delivered', 'unshippable' ), true ) ) {
                self::record_installed_parts( $booking, $order );
                $order = \FluentCart\App\Models\Order::query()->find( $order_id );
                if ( ! $order ) { return;
                }
                $physical = $shipping::getFulfillmentTotals( $order_id );
            }
            if ( ! $close_order ) { return;
            }
            $result = OrderCompletionPolicy::status( $booking, array(
                'type' => (string) $order->type,
                'status' => (string) $order->status,
                'payment_status' => (string) $order->payment_status,
                'shipping_status' => (string) $order->shipping_status,
                'total' => (int) $order->total_amount,
                'paid' => (int) $order->total_paid,
                'refund' => (int) $order->total_refund,
            ), $physical );
            if ( 'ready' !== $result ) { return;
            }

            // Native order transition emits the standard status and activity hooks.
            // It does not create money, invent delivery, or overwrite transactions.
            ( new \FluentCart\App\Helpers\StatusHelper( $order ) )->changeOrderStatus(
                \FluentCart\App\Helpers\Status::ORDER_COMPLETED,
                \FluentCart\App\Helpers\Status::PAYMENT_PAID,
                (string) $order->payment_method_title,
                (string) $order->payment_method
            );
            \HVACB\Automation\WorkflowEvents::log(
                $booking, 'fluentcart_order_completed', 'Order closed after service and payment',
                'Confirmed service completion, settled native payment and physical fulfilment verified on order #' . $order_id . '.',
                'native-complete-' . $order_id
            );
        } catch ( \Throwable $e ) {
            error_log( '[HVACB] Native completion failed for booking ' . $booking_id . ': ' . $e->getMessage() );
        } finally {
            unset( self::$running[ $booking_id ] );
        }
    }

    private static function record_installed_parts( array $booking, $order ): void {
        $items = \FluentCart\App\Models\OrderItem::query()
            ->where( 'order_id', (int) $order->id )
            ->where( 'fulfillment_type', 'physical' )->get();
        $remaining = array();
        foreach ( $items as $item ) {
            $qty = (int) $item->unitsLeft() - (int) $item->shippedUnitsKept();
            if ( $qty > 0 ) { $remaining[] = array( 'order_item_id' => (int) $item->id, 'qty' => $qty );
            }
        }
        if ( ! $remaining ) { return;
        }
        // Installed on-site is not a dispatched parcel. Keep FluentCart's native
        // stock, shipment and audit events, but do not send a second shipping
        // or delivery email on top of HVACB's service completion message.
        $quiet_shipping = static function ( $send, $context ) {
            $event = is_array( $context ) ? (string) ( $context['event'] ?? '' ) : '';
            return false !== strpos( $event, 'shipping' ) || false !== strpos( $event, 'shipment' )
                || false !== strpos( $event, 'delivered' ) ? false : $send;
        };
        add_filter( 'fluent_cart/should_send_email_notification', $quiet_shipping, 9, 2 );
        try {
            $shipment = \FluentCart\App\Services\ShipmentService::createShipment( $order, array(
                'carrier_slug' => 'manual',
                'carrier_name' => 'Installed during service',
                'items' => $remaining,
                'notify_customer' => false,
                'notes' => 'Installed/handed over during completed service ' . (string) $booking['booking_id'],
                'shipped_at' => (string) ( $booking['completed_at'] ?? gmdate( 'Y-m-d H:i:s' ) ),
            ) );
            if ( is_wp_error( $shipment ) ) {
                error_log( '[HVACB] Installed parts need manual fulfilment on order ' . (int) $order->id . ': ' . $shipment->get_error_message() );
                return;
            }
            $delivered = \FluentCart\App\Services\ShipmentService::updateShipmentStatus( $shipment, 'delivered' );
            if ( is_wp_error( $delivered ) ) {
                error_log( '[HVACB] Created native shipment #' . (int) $shipment->id . ' but delivery confirmation failed: ' . $delivered->get_error_message() );
                return;
            }
        } finally {
            remove_filter( 'fluent_cart/should_send_email_notification', $quiet_shipping, 9 );
        }
        \HVACB\Automation\WorkflowEvents::log(
            $booking, 'installed_parts_fulfilled', 'Parts installed during service',
            'Shipment #' . (int) $shipment->id . ' records the installed parts with no shipping notification.',
            'installed-parts-' . (int) $shipment->id
        );
    }
}
