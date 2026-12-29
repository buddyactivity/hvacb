<?php
/**
 * Group 4 account reward content adapter only; AccountMail remains sole sender.
 *
 * Runs AFTER AccountMail has built and wrapped the authoritative welcome or
 * profile award, but BEFORE its existing wp_mail. Returns original HTML on
 * any invalid context, snapshot or rendering issue. Never changes user meta,
 * entitlement, ledgers, claims, recipient or account email subject.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailAccountRewardsDesign {
    public static function register(): void {
        add_filter( 'hvacb_account_reward_wrapped', array( __CLASS__, 'filter_wrapped' ), 110, 4 );
    }

    public static function filter_wrapped( $original, $kind = '', $user = null, $event = array() ) {
        if ( ! is_string( $original ) || trim( $original ) === '' || ! is_array( $event ) ) {
            return $original;
        }
        $key = 'account.' . (string) $kind;
        if ( ! EmailLoyaltyDesignContract::is_account( $key )
            || ! EmailLoyaltyDesignContract::eligible_account( $key, $user, $event ) ) {
            return $original;
        }
        try {
            $approved = EmailNativeNonFinancialDesign::approved( $key );
            if ( ! is_array( $approved ) ) { return $original;
            }
            $facts = array( 'name' => (string) ( $user->display_name ?? '' ) );
            $rendered = EmailNativeNonFinancialDesign::render( $key, $approved, $facts );
            if ( ! is_array( $rendered ) ) { return $original;
            }
            $merged = EmailLoyaltyDesignContract::preserve_native( $key,
                array( 'subject' => (string) ( $event['subject'] ?? '' ), 'html' => $original ),
                $rendered );
            if ( ! is_array( $merged ) || trim( (string) ( $merged['html'] ?? '' ) ) === '' ) {
                return $original;
            }
            return (string) $merged['html'];
        } catch ( \Throwable $e ) {
            return $original;
        }
    }
}
