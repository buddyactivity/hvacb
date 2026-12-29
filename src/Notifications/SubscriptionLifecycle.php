<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;
use HVACB\Commerce\OrderLinkStore;
defined( 'ABSPATH' ) || exit;

/**
 * Native FluentCart subscription events -> existing private booking conversation.
 * This does not send mail, alter native billing or grant service-plan benefits.
 * The original purchase booking is the authorized customer/team identity anchor.
 */
final class SubscriptionLifecycle {
    public static function register(): void {
        $hooks = array(
            'fluent_cart/subscription_activated' => 'activated',
            'fluent_cart/subscription_renewed' => 'renewed',
            'fluent_cart/subscription_canceled' => 'canceled',
            'fluent_cart/subscription_paused' => 'paused',
            'fluent_cart/subscription_resumed' => 'resumed',
            'fluent_cart/renewal_created' => 'invoice_due',
        );
        foreach ( $hooks as $hook => $status ) {
            add_action( $hook, static function ( $payload ) use ( $status ) {
                self::observe( $payload, $status );
            }, 90, 1 );
        }
    }

    public static function observe( $payload, string $event ): int {
        if ( ! is_array( $payload ) || ! isset( $payload['subscription'] ) ||
            ! is_object( $payload['subscription'] ) ) { return 0;
        }
        $subscription = $payload['subscription'];
        $id = (int) ( $subscription->id ?? 0 );
        $parent = (int) ( $subscription->parent_order_id ?? 0 );
        if ( $id < 1 || $parent < 1 ) { return 0;
        }
        $link = ( new OrderLinkStore() )->by_order_id( $parent );
        if ( ! $link || (int) ( $link['booking_id'] ?? 0 ) < 1 ) { return 0;
        }
        $booking = ( new BookingRepository() )->find( (int) $link['booking_id'] );
        if ( ! $booking || 'success' !== (string) ( $booking['status'] ?? '' ) ||
            ! empty( $booking['is_test'] ) ) { return 0;
        }

        $order = $payload['order'] ?? $payload['new_order'] ?? null;
        $order_id = is_object( $order ) ? (int) ( $order->id ?? 0 ) : 0;
        if ( 'renewed' === $event && $order_id < 1 ) { return 0;
        }
        if ( 'invoice_due' === $event && $order_id < 1 ) { return 0;
        }
        $revision = 'sub:' . $id . ':' . $event . ':' .
            ( $order_id ?: (string) ( $subscription->updated_at ?? '' ) );
        try {
            return NotificationJournal::publish_booking(
                'subscription.' . $event, $booking, $revision, array(
                    'order_id' => $order_id ?: $parent,
                    'status' => (string) ( $subscription->status ?? '' ),
                )
            );
        } catch ( \Throwable $error ) {
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                error_log( 'HVACB native subscription inbox sync error' );
            }
            return 0;
        }
    }
}
