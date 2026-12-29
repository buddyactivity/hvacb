<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Booking completion and payment are separate facts. FluentCart order completion
 * requires both, plus a real fulfilment decision for physical products.
 * This class is pure apart from settings(); status() is safe to unit-test.
 */
final class OrderCompletionPolicy {
    public const PAYMENT_MODES = array( 'manual', 'ask', 'auto' );
    public const PARTS_MODES   = array( 'manual', 'on_complete', 'on_complete_paid' );

    /**
     * Owner choices for "When a job is finished".
     * payment_on_complete: manual | ask | auto (default auto)
     * parts_delivery: manual | on_complete | on_complete_paid (default on_complete_paid)
     * physical_fulfilment is kept as a derived manual|installed value for older callers.
     */
    public static function settings(): array {
        $s = get_option( 'hvacb_booking', array() );
        return self::normalise( is_array( $s ) ? $s : array() );
    }

    /** Pure: turns a stored option array into the effective settings, migrating the legacy key. */
    public static function normalise( array $s ): array {
        $pay = sanitize_key( (string) ( $s['payment_on_complete'] ?? 'auto' ) );
        $pay = in_array( $pay, self::PAYMENT_MODES, true ) ? $pay : 'auto';

        if ( isset( $s['parts_delivery'] ) ) {
            $parts = sanitize_key( (string) $s['parts_delivery'] );
        } elseif ( isset( $s['physical_fulfilment'] ) ) {
            // Legacy: manual stays manual, installed becomes on_complete.
            $parts = 'installed' === sanitize_key( (string) $s['physical_fulfilment'] ) ? 'on_complete' : 'manual';
        } else {
            $parts = 'on_complete_paid';
        }
        $parts = in_array( $parts, self::PARTS_MODES, true ) ? $parts : 'on_complete_paid';

        return array(
            'complete_paid_orders' => ! isset( $s['complete_paid_orders'] ) || ! empty( $s['complete_paid_orders'] ),
            'payment_on_complete'  => $pay,
            'parts_delivery'       => $parts,
            'physical_fulfilment'  => 'manual' === $parts ? 'manual' : 'installed',
        );
    }

    /**
     * @param array $b Booking fields from BookingRepository.
     * @param array $o Native order status, currency-independent minor units.
     * @param array $physical Native physical fulfillment totals (total, fulfilled).
     * @param bool $enabled Owner's automatic completion preference.
     * @return string ready|already_closed|payment_due|parts_due|not_ready|manual|refund_review
     */
    public static function status( array $b, array $o, array $physical, bool $enabled = true ): string {
        if ( 'completed' === (string) ( $o['status'] ?? '' ) ) { return 'already_closed';
        }
        if ( ! $enabled ) { return 'manual';
        }
        if ( 'success' !== (string) ( $b['status'] ?? '' ) || ! empty( $b['is_test'] )
            || ! empty( $b['is_enquiry'] ) || 'confirmed' !== (string) ( $b['confirmation_status'] ?? '' )
            || 'completed' !== (string) ( $b['fulfilment_status'] ?? '' )
            || 'payment' !== (string) ( $o['type'] ?? '' )
            || in_array( (string) ( $o['status'] ?? '' ), array( 'cancelled', 'canceled', 'failed', 'refunded' ), true ) ) {
            return 'not_ready';
        }
        if ( (int) ( $o['refund'] ?? 0 ) > 0 ) { return 'refund_review';
        }
        $total = (int) ( $o['total'] ?? 0 );
        $paid = (int) ( $o['paid'] ?? 0 );
        if ( $total <= 0 || $paid < $total || 'paid' !== (string) ( $o['payment_status'] ?? '' ) ) { return 'payment_due';
        }
        if ( $paid > $total ) { return 'refund_review';
        }
        if ( (int) ( $physical['total'] ?? 0 ) > 0
            && ( (int) ( $physical['fulfilled'] ?? 0 ) < (int) $physical['total']
                || ! in_array( (string) ( $o['shipping_status'] ?? '' ), array( 'delivered', 'unshippable' ), true ) ) ) {
            return 'parts_due';
        }
        return 'ready';
    }
}
