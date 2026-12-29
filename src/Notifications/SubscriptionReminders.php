<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;
use HVACB\Commerce\OrderLinkStore;
use HVACB\Payments\SubscriptionCollections;
use HVACB\Support\Currency;
defined( 'ABSPATH' ) || exit;

/**
 * Optional transactional reminders, configured ONLY from HVACB Notifications.
 * Native FluentCart renewal invoices, due dates and payment balances are authoritative.
 * No automatic charge, status changes or customer "paid" acknowledgement.
 */
final class SubscriptionReminders {
    const HOOK = 'hvacb_subscription_reminder_scan';
    public static function register(): void {
        add_action( 'init', array( __CLASS__, 'schedule' ), 100 );
        add_action( self::HOOK, array( __CLASS__, 'send_due' ) );
    }
    public static function schedule(): void {
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time() + 1800, 'daily', self::HOOK );
        }
    }
    public static function send_due(): int {
        $settings = NotificationSettings::get();
        if ( empty( $settings['subscription_renewal_email'] ) ) { return 0;
        }
        $sent = 0;
        $model = '\FluentCart\App\Models\Order';
        if ( ! class_exists( $model ) ) { return 0;
        }
        foreach ( SubscriptionCollections::pending( 100 ) as $row ) {
            if ( 'manual' !== $row['collection_method'] ||
                in_array( (string) ( $row['subscription_status'] ?? '' ), array( 'canceled', 'paused', 'completed', 'expired' ), true ) ||
                ! in_array( $row['status'], array( 'pending', 'partially_paid' ), true ) ) { continue;
            }
            $order = $model::query()->find( (int) $row['invoice_id'] );
            if ( ! $order || (int) $order->total_paid >= (int) $order->total_amount ||
                (int) ( $order->total_refund ?? 0 ) > 0 ) { continue;
            }
            $due_string = (string) $order->getMeta( 'due_date', '' );
            $due = $due_string ? strtotime( $due_string . ' UTC' ) : false;
            if ( ! $due ) { continue;
            }
            $days = (int) $settings['subscription_reminder_days'];
            $now = time();
            $stage = $due < $now ? 'overdue' : ( $due - $now <= $days * DAY_IN_SECONDS ? 'upcoming' : '' );
            if ( ! $stage ) { continue;
            }
            $marker = 'hvacb_subscription_email_' . $stage;
            if ( $order->getMeta( $marker, '' ) ) { continue;
            }
            $parent_id = (int) $order->parent_id;
            $link = ( new OrderLinkStore() )->by_order_id( $parent_id );
            if ( ! $link || (int) ( $link['booking_id'] ?? 0 ) < 1 ) { continue;
            }
            $booking = ( new BookingRepository() )->find( (int) $link['booking_id'] );
            if ( ! $booking || empty( $booking['email_verified'] ) || ! empty( $booking['is_test'] ) ||
                'success' !== (string) $booking['status'] ) { continue;
            }
            $email = strtolower( (string) $row['customer'] );
            if ( ! is_email( $email ) || 0 !== strcasecmp( $email, (string) $booking['customer_email'] ) ) { continue;
            }
            $title = 'overdue' === $stage ? 'Subscription renewal payment overdue' : 'Subscription renewal payment due soon';
            $amount = Currency::format( (int) $row['balance'], (string) $row['currency'] );
            $message = sprintf( "Your recurring subscription renewal invoice #%d has an outstanding balance of %s.\nDue date: %s (UTC).\nSelected payment preference: %s.\nPlease contact the business or use your existing payment instructions. Do not pay twice if you have already transferred funds.\nPayments are confirmed only after the business verifies receipt.",
                (int) $row['invoice_id'], $amount, $due_string, (string) ( $row['method'] ?: 'manual payment' ) );
            // A named lock prevents two overlapping cron processes from
            // emailing the same native invoice. Revalidate payment state
            // INSIDE the lock; an order could have been paid since the scan.
            global $wpdb;
            $lock = substr( $wpdb->prefix . 'hvacb_invoice_email_' . (int) $row['invoice_id'], 0, 64 );
            if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) { continue;
            }
            try {
                $current = $model::query()->find( (int) $row['invoice_id'] );
                if ( ! $current || $current->payment_status === 'paid' ||
                    (int) $current->total_paid >= (int) $current->total_amount ||
                    (int) $current->total_amount - (int) $current->total_paid !== (int) $row['balance'] ||
                    (int) ( $current->total_refund ?? 0 ) > 0 ||
                    (string) $current->getMeta( $marker, '' ) !== '' ) { continue;
                }
                // Re-read the due date; never send stale timing or paid balance.
                if ( (string) $current->getMeta( 'due_date', '' ) !== $due_string ) { continue;
                }
                $subscription_model = '\FluentCart\App\Models\Subscription';
                $live_sub = class_exists( $subscription_model )
                    ? $subscription_model::query()->where( 'parent_order_id', (int) $current->parent_id )->first()
                    : null;
                if ( ! $live_sub || 'manual' !== (string) $live_sub->collection_method ||
                    in_array( (string) $live_sub->status, array( 'canceled', 'paused', 'completed', 'expired' ), true ) ) { continue;
                }
                // This timestamp records accepted outgoing mail submission,
                // not guaranteed inbox delivery. Retry on wp_mail failure.
                if ( wp_mail( $email, $title, $message ) ) {
                    $current->updateMeta( $marker, gmdate( 'Y-m-d H:i:s' ) );
                    \HVACB\Support\LastSent::mark( 'subscription:renewal_' . $stage );
                    $sent++;
                }
            } finally {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            }
        }
        return $sent;
    }
}
