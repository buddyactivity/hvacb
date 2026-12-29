<?php
/**
 * Applies an approved design introduction to the three loyalty notices.
 * The senders (ExpiryReminders, RewardCardEmail) pass their already wrapped
 * message through a filter just before wp_mail. Any problem returns it unchanged.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class EmailRewardNoticeDesignAdapter {
    public static function register(): void {
        add_filter( 'hvacb_expiry_email_wrapped', array( __CLASS__, 'filter_expiry' ), 115, 3 );
        add_filter( 'hvacb_reward_card_email_wrapped', array( __CLASS__, 'filter_card' ), 115, 3 );
    }

    /** $facts: the same values the native builder used, plus the user's name/business/link. */
    public static function filter_expiry( $mail, $kind = '', $facts = array() ) {
        $key = $kind === 'points' ? 'loyalty.points_expiring'
            : ( $kind === 'vouchers' ? 'loyalty.voucher_expiring' : '' );
        return self::apply( $mail, $key, $facts );
    }

    public static function filter_card( $mail, $card = array(), $facts = array() ) {
        $facts = is_array( $facts ) ? $facts : array();
        $facts['card'] = is_array( $card ) ? (string) ( $card['name'] ?? '' ) : '';
        return self::apply( $mail, 'loyalty.scratch_card', $facts );
    }

    private static function apply( $mail, string $key, $facts ) {
        if ( $key === '' || ! is_array( $mail ) || ! is_array( $facts )
            || ! EmailRewardNoticeDesignContract::supports( $key )
            || ! EmailRewardNoticeDesignContract::eligible( $key, $facts ) ) {
            return $mail;
        }
        try {
            $snapshot = EmailNativeNonFinancialDesign::approved( $key );
            if ( ! is_array( $snapshot ) ) { return $mail;
            }
            $rendered = EmailNativeNonFinancialDesign::render( $key, $snapshot, $facts );
            if ( ! is_array( $rendered ) ) { return $mail;
            }
            $merged = EmailRewardNoticeDesignContract::preserve_native( $key, $mail, $rendered );
            if ( ! is_array( $merged ) || ! is_string( $merged['html'] ?? null ) ) { return $mail;
            }
            $mail['html'] = $merged['html'];
        } catch ( \Throwable $e ) {
            return $mail;
        }
        return $mail;
    }
}
