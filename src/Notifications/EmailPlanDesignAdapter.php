<?php
/**
 * Group 5: content-only post-native plan email design adapter.
 *
 * Existing PlanMail remains the only sender, owner settings/feature flag,
 * entitlement ledger and visit offers remain authoritative. The original
 * hvacb_plan_email filter and wp_mail call follow this optional visual intro.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailPlanDesignAdapter {
    public static function register(): void {
        add_filter( 'hvacb_plan_email_wrapped', array( __CLASS__, 'filter_wrapped' ), 115, 4 );
        // Owner-triggered one-off design builder; does nothing unless its option is set.
        EmailDesignSeed::register();
    }

    public static function filter_wrapped( $mail, $kind = '', $entitlement = array(), $facts = array() ) {
        if ( ! is_array( $mail ) || ! is_array( $entitlement )
            || ! is_array( $facts ) ) { return $mail;
        }
        $key = 'plan.' . (string) $kind;
        if ( ! EmailPlanDesignContract::supports( $key )
            || ! EmailPlanDesignContract::eligible( $key, $entitlement, $facts ) ) {
            return $mail;
        }
        try {
            $snapshot = EmailNativeNonFinancialDesign::approved( $key );
            if ( ! is_array( $snapshot ) ) { return $mail;
            }
            $rendered = EmailNativeNonFinancialDesign::render( $key, $snapshot, $facts );
            if ( ! is_array( $rendered ) ) { return $mail;
            }
            $merged = EmailPlanDesignContract::preserve_native( $key, $mail, $rendered );
            if ( ! is_array( $merged ) || ! is_string( $merged['html'] ?? null ) ) {
                return $mail;
            }
            // Do not change PlanMail's native verified subject or route.
            $mail['html'] = $merged['html'];
        } catch ( \Throwable $e ) {
            return $mail;
        }
        return $mail;
    }
}
