<?php
/**
 * HVACB-scoped protection against FluentCart prematurely closing paid service orders.
 * Independently loaded by HVACB Core\Plugin::boot(), not a FluentCart vendor edit.
 */
namespace HVACB\Commerce;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

final class BookingDigitalCompletionGuard {
    public static function register(): void {
        add_filter( 'fluent_cart/order_status/auto_complete_digital_order', array( __CLASS__, 'filter' ), 10, 2 );
    }

    /**
     * Preserve FluentCart behavior for unrelated digital orders and missing data.
     * Suppress auto-completion only when this is positively identified as the
     * primary FluentCart order of an HVACB booking with unfinished service.
     *
     * @param mixed $allow    FluentCart's original filter value; keep it unchanged
     *                        except for positively matched unfinished bookings.
     * @param mixed $context  FluentCart's ['order' => Order] argument.
     * @return mixed
     */
    public static function filter( $allow, $context ) {
        if ( ! $allow || ! is_array( $context ) || ! isset( $context['order'] )
            || ! is_object( $context['order'] ) ) {
            return $allow;
        }
        $order_id = (int) ( $context['order']->id ?? 0 );
        if ( $order_id < 1 ) { return $allow;
        }

        try {
            $link = ( new OrderLinkStore() )->by_order_id( $order_id );
            if ( ! is_array( $link ) || 'primary' !== (string) ( $link['role'] ?? '' )
                || 'fluentcart' !== (string) ( $link['provider'] ?? '' ) ) {
                return $allow;
            }
            $booking_id = (int) ( $link['booking_id'] ?? 0 );
            if ( $booking_id < 1 ) { return $allow;
            }
            $booking = ( new BookingRepository() )->find( $booking_id );
            if ( ! is_array( $booking ) ) { return $allow;
            }
            // Do not confuse payment with service fulfilment.
            return 'completed' === (string) ( $booking['fulfilment_status'] ?? '' ) ? $allow : false;
        } catch ( \Throwable $e ) {
            // Avoid interrupting payment reconciliation if a lookup fails.
            error_log( '[HVACB] Digital order completion guard lookup failed for order #' . $order_id );
            return $allow;
        }
    }
}
