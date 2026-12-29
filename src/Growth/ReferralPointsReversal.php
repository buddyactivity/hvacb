<?php
namespace HVACB\Growth;

use HVACB\Loyalty\MyCredLedger;
use HVACB\Loyalty\CustomerLock;

defined( 'ABSPATH' ) || exit;

/**
 * Refund reconciliation for BOTH recipients, using native myCred history and
 * native RedemptionStore status transitions. Never claim full reversal if a
 * redeemed voucher or insufficient points requires manual intervention.
 */
final class ReferralPointsReversal {
    public static function reconcile( int $limit = 50 ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'hvacb_referral_attributions';
        $rows = $wpdb->get_results(
            "SELECT * FROM {$table} WHERE status='refund_review' ORDER BY id ASC LIMIT " .
                min( 100, max( 1, $limit ) ), ARRAY_A
        ) ?: array();
        foreach ( $rows as $row ) { self::reverse( $row );
        }
    }

    public static function reverse_for_booking( int $booking_id ): void {
        if ( $booking_id < 1 ) { return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'hvacb_referral_attributions';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE booking_id=%d AND status='refund_review'",
            $booking_id
        ), ARRAY_A );
        if ( $row ) { self::reverse( $row );
        }
    }

    private static function refund_side( array $row, string $side, array $benefit ): bool {
        $kind = (string) ( $benefit['kind'] ?? '' );
        if ( 'friend' === $side && in_array( $kind, array( 'amount','percentage' ), true ) ) {
            // Original FluentCart first-order discount reverses through its order refund.
            return true;
        }
        $ref_id = (int) $row['id'];
        $key = 'referrer' === $side ? 'hvacb_referral_' . $ref_id : 'hvacb_referral_friend_' . $ref_id;
        if ( 'points' !== $kind ) {
            $store = new RedemptionStore();
            $voucher = $store->find_by_key( $key . '_voucher' );
            if ( ! $voucher ) { return true; // Nothing was issued.
            }
            if ( 'void' === (string) $voucher['status'] ) { return true;
            }
            if ( 'issued' !== (string) $voucher['status'] ||
                ! empty( $voucher['booking_id'] ) ) { return false; // In use; owner review.
            }
            return $store->transition( (int) $voucher['id'], RedemptionState::ISSUED, RedemptionState::VOID );
        }

        $events = new GrowthEventRepository();
        $event = $events->find_by_key( $key );
        if ( ! $event ) { return true;
        }
        $uid = 'referrer' === $side
            ? (int) $row['referrer_user_id']
            : self::friend_user( (int) $row['booking_id'] );
        if ( $uid < 1 && in_array( (string) ( $event['status'] ?? '' ),
            array( 'pending_user','void_refunded','void_cancelled','held_refund_review' ), true ) ) {
            $events->update( (int) $event['id'], array( 'status' => 'void_refunded' ) );
            return true; // Never credited: no customer balance to debit.
        }
        if ( $uid < 1 ) { return false;
        }
        $points = (int) $event['points'];
        $event_id = (int) $event['id'];
        $ledger = new MyCredLedger();
        if ( ! MyCredLedger::available() || ! MyCredLedger::history_available() ) { return false;
        }
        $reverse_key = 'referrer' === $side ? 'hvacb_referral_reversal' : 'hvacb_referral_friend_reversal';
        if ( $ledger->has_entry( $uid, $reverse_key, $event_id ) ) { return true;
        }
        $credited = $ledger->has_entry( $uid, 'hvacb_booking_milestone', $event_id );
        if ( ! $credited ) {
            if ( in_array( (string) ( $event['status'] ?? '' ),
                array( 'pending_user','void_refunded','void_cancelled','held_refund_review' ), true ) ) {
                $events->update( $event_id, array( 'status' => 'void_refunded' ) );
                return true;
            }
            return false; // Ambiguous history: manual review, not a false reversal.
        }
        if ( $points < 1 || (int) $ledger->balance( $uid ) < $points ) { return false;
        }
        return $ledger->subtract( $uid, $points, $reverse_key, $event_id,
                'Referral benefit reversed: qualifying order refunded' ) &&
            $ledger->has_entry( $uid, $reverse_key, $event_id );
    }

    private static function friend_user( int $booking_id ): int {
        $booking = ( new \HVACB\Booking\BookingRepository() )->find( $booking_id );
        return $booking && is_email( $booking['customer_email'] )
            ? (int) email_exists( $booking['customer_email'] ) : 0;
    }

    private static function reverse( array $row ): void {
        $id = (int) $row['id'];
        if ( $id < 1 ) { return;
        }
        $snapshot = json_decode( (string) ( $row['benefit_snapshot'] ?? '' ), true );
        $snapshot = is_array( $snapshot ) ? $snapshot : array();
        $cfg = ReferralAttribution::settings();
        $referrer = is_array( $snapshot['referrer'] ?? null ) ? $snapshot['referrer'] : $cfg['referrer_benefit'];
        $friend = is_array( $snapshot['friend'] ?? null ) ? $snapshot['friend'] : $cfg['friend_benefit'];
        $referrer_uid = (int) $row['referrer_user_id'];
        $friend_uid = self::friend_user( (int) $row['booking_id'] );
        if ( $referrer_uid < 1 ) { return;
        }
        $lock = CustomerLock::runner();
        $referrer_ok = (bool) call_user_func( $lock, $referrer_uid, static function () use ( $row, $referrer ) {
            return self::refund_side( $row, 'referrer', $referrer );
        } );
        if ( ! $referrer_ok ) { return;
        }
        $friend_ok = in_array( (string) ( $friend['kind'] ?? '' ), array( 'amount','percentage' ), true );
        if ( ! $friend_ok && $friend_uid > 0 ) {
            $friend_ok = (bool) call_user_func( $lock, $friend_uid, static function () use ( $row, $friend ) {
                return self::refund_side( $row, 'friend', $friend );
            } );
        }
        // A missing WP customer still permits refunding an unissued voucher,
        // but posted points require an identified user and verifiable myCred log.
        if ( ! $friend_ok && $friend_uid < 1 ) {
            $friend_ok = self::refund_side( $row, 'friend', $friend );
        }
        if ( ! $friend_ok ) { return;
        }
        global $wpdb;
        $wpdb->update( $wpdb->prefix . 'hvacb_referral_attributions', array(
            'status' => 'reversed', 'updated_at' => current_time( 'mysql', true )
        ), array( 'id' => $id, 'status' => 'refund_review' ), array( '%s','%s' ), array( '%d','%s' ) );
    }
}
