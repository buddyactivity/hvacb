<?php
/**
 * HVACB email library: one virtual, per-site catalogue, not cloned campaigns.
 * Reads the existing business feature flags and customer email switches.
 * No migration, cron, send hook, provider credentials, or outbound mail.
 */
namespace HVACB\Notifications;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\TerminologyRegistry;
use HVACB\Marketing\CampaignBuilder;
use HVACB\Plans\PlanEmail;
use HVACB\Plans\PlanMail;
use HVACB\Plans\PlanService;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

final class EmailCatalogue {
    const VERSION = 1;

    /** Stable machine keys; never use translated labels as ids. */
    public static function entries(): array {
        $rows = array();
        $booking_on = BookingMail::settings();
        $booking_labels = array(
            'enquiry_received' => 'Enquiry received', 'request_received' => 'Request received',
            'confirmed' => 'Confirmed', 'declined' => 'Request declined',
            'rescheduled' => 'Time changed', 'cancelled' => 'Cancelled',
            'reminder_24h' => 'Day-before reminder', 'reminder_same_day' => 'Same-day reminder',
            'completed' => 'Completed', 'points_earned' => 'Points earned',
            'no_show' => 'Missed appointment', 'invoice' => 'Invoice',
            'payment_received' => 'Payment received', 'payment_due' => 'Balance due',
            'payment_failed' => 'Payment failed', 'refunded' => 'Refund issued',
        );
        foreach ( BookingEmail::KINDS as $kind ) {
            $feature = 'appointments';
            if ( 'invoice' === $kind ) { $feature = 'invoices';
            }
            if ( in_array( $kind, array( 'payment_received', 'payment_due', 'payment_failed', 'refunded' ), true ) ) { $feature = 'payments';
            }
            if ( 'points_earned' === $kind ) { $feature = 'loyalty';
            }
            $available = BusinessConfiguration::enabled( $feature );
            $group = in_array( $kind, array( 'invoice', 'payment_received', 'payment_due', 'payment_failed', 'refunded' ), true )
                ? 'Payments & invoices' : ( 'points_earned' === $kind ? 'Loyalty' : 'Bookings & appointments' );
            $rows[ 'booking.' . $kind ] = array(
                'key' => 'booking.' . $kind, 'group' => $group,
                'label' => $booking_labels[ $kind ] ?? ucwords( str_replace( '_', ' ', $kind ) ),
                'source' => 'HVACB', 'kind' => $kind, 'feature' => $feature,
                'available' => $available, 'enabled' => $available && ! empty( $booking_on[ $kind ] ),
                'required' => false, 'preview' => true,
            );
        }
        $account_on = AccountMail::settings();
        foreach ( AccountEmail::KINDS as $kind ) {
            $available = BusinessConfiguration::enabled( 'loyalty' );
            $rows[ 'account.' . $kind ] = array(
                'key' => 'account.' . $kind, 'group' => 'Loyalty',
                'label' => 'welcome' === $kind ? 'Welcome points' : 'Profile completion points',
                'source' => 'HVACB', 'kind' => $kind, 'feature' => 'loyalty',
                'available' => $available, 'enabled' => $available && ! empty( $account_on[ $kind ] ),
                'required' => false, 'preview' => true,
            );
        }
        $plan_on = PlanMail::settings();
        foreach ( PlanEmail::KINDS as $kind ) {
            $available = PlanService::enabled();
            $rows[ 'plan.' . $kind ] = array(
                'key' => 'plan.' . $kind, 'group' => 'Plans & packages',
                'label' => ucwords( str_replace( '_', ' ', $kind ) ),
                'source' => 'HVACB', 'kind' => $kind, 'feature' => 'plans',
                'available' => $available, 'enabled' => $available && ! empty( $plan_on[ 'email_' . $kind ] ),
                'required' => false, 'preview' => true,
            );
        }
        // Loyalty notices sent by the rewards engine. Their switch is the rewards setting
        // "days before points or a voucher expire" (0 = off); scratch cards follow the rewards feature.
        $rewards_on = \HVACB\Growth\RewardsService::enabled();
        $warn_days  = $rewards_on ? (int) ( \HVACB\Growth\RewardsService::configuration()['expiry_warning_days'] ?? 0 ) : 0;
        $points_days = $rewards_on ? (int) ( \HVACB\Growth\RewardsService::configuration()['points_expiry_days'] ?? 0 ) : 0;
        $loyalty_available = BusinessConfiguration::enabled( 'loyalty' ) && $rewards_on;
        $notice_rows = array(
            'points_expiring' => array( 'Points about to expire', $warn_days > 0 && $points_days > 0 ),
            'voucher_expiring' => array( 'Reward about to expire', $warn_days > 0 ),
            'scratch_card' => array( 'Scratch card waiting', true ),
        );
        foreach ( $notice_rows as $kind => $notice ) {
            $rows[ 'loyalty.' . $kind ] = array(
                'key' => 'loyalty.' . $kind, 'group' => 'Loyalty',
                'label' => $notice[0], 'source' => 'HVACB', 'kind' => $kind, 'feature' => 'loyalty',
                'available' => $loyalty_available, 'enabled' => $loyalty_available && $notice[1],
                'required' => false, 'preview' => true,
            );
        }
        $rows['identity.verification'] = array(
            'key' => 'identity.verification', 'group' => 'Identity & security',
            'label' => 'Sign-in verification code', 'source' => 'HVACB', 'kind' => 'verification',
            'feature' => 'identity', 'available' => true, 'enabled' => true,
            'required' => true, 'preview' => false,
        );
        return $rows;
    }

    public static function get( string $key ): ?array {
        $rows = self::entries();
        return $rows[ $key ] ?? null;
    }

    /** Never assert a suggested From address is authenticated. */
    public static function identity(): array {
        $business = Brand::get();
        $host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
        $allowed = (bool) preg_match( '/^[a-z0-9][a-z0-9.-]*\.hvacb\.com$/D', $host );
        $reply = sanitize_email( (string) ( $business['email'] ?? '' ) );
        return array(
            'business' => (string) ( $business['name'] ?? get_bloginfo( 'name' ) ),
            'website' => home_url( '/' ), 'host' => $host,
            'proposed_from' => $allowed ? 'bookings@' . $host : '',
            'reply_to' => is_email( $reply ) ? $reply : '',
            'authenticated' => false, // only a provider/DNS verification can establish this.
            'mode' => 'preview_only',
        );
    }

    /**
     * Assemble using current native message builders and the real site's design.
     * The caller must supply actual event facts for production use in a future phase.
     * This class never sends anything and never invents customer financial facts.
     */
    public static function compose( string $key, array $facts ): ?array {
        $entry = self::get( $key );
        if ( ! $entry || empty( $entry['preview'] ) || empty( $entry['available'] ) ) { return null;
        }
        $parts = explode( '.', $key, 2 );
        $area = $parts[0];
        $kind = $parts[1] ?? '';
        $facts['business'] = (string) ( Brand::get()['name'] ?? '' );
        $facts['word'] = strtolower( TerminologyRegistry::singular( 'booking' ) );
        $mail = null;
        if ( 'booking' === $area ) {
            $facts['custom'] = (string) ( BookingMail::texts()[ $kind ] ?? '' );
            $mail = BookingEmail::build( $kind, $facts );
        } elseif ( 'account' === $area ) {
            $facts['custom'] = (string) ( AccountMail::texts()[ $kind ] ?? '' );
            $mail = AccountEmail::build( $kind, $facts );
        } elseif ( 'plan' === $area ) {
            $facts['custom'] = (string) ( PlanMail::texts()[ $kind ] ?? '' );
            // Plan visit emails read 'due' as a date; booking emails read it as an amount.
            if ( isset( $facts['due_date'] ) ) { $facts['due'] = $facts['due_date'];
            }
            $mail = PlanEmail::build( $kind, $facts );
        }
        elseif ( 'loyalty' === $area ) {
            $sample = EmailRewardNoticeDesignContract::sample_facts( $key );
            if ( 'scratch_card' === $kind ) {
                $mail = RewardCardEmail::build( array( 'name' => $sample['card'], 'expires' => $sample['expires'] ), $facts + $sample );
            } else {
                $mail = ExpiryEmail::build( 'points_expiring' === $kind ? 'points' : 'vouchers', $facts + $sample );
            }
        }
        if ( ! $mail || empty( $mail['subject'] ) || empty( $mail['html'] ) ) { return null;
        }
        return array(
            'key' => $key, 'subject' => (string) $mail['subject'],
            'html' => EmailStudioLayout::wrap( CampaignBuilder::brand(), $key, (string) $mail['subject'], (string) $mail['html'] ),
            'category' => 'transactional', 'mode' => 'preview_only',
        );
    }

    /** Clearly synthetic data: preview only, not a customer/order lookup. */
    public static function sample_facts(): array {
        $business = Brand::get();
        $currency = \HVACB\Support\Currency::show( 125000 );
        return array(
            'name' => 'Sample Customer', 'business' => (string) ( $business['name'] ?? '' ),
            'phone' => (string) ( $business['phone'] ?? '' ), 'reference' => 'PREVIEW-001',
            'services' => 'Example ' . strtolower( TerminologyRegistry::singular( 'service' ) ),
            'when' => wp_date( 'j M Y, g:i a', time() + 2 * DAY_IN_SECONDS ),
            'where' => (string) ( $business['address'] ?? '' ), 'map' => '',
            'staff' => '', 'total' => $currency, 'paid' => $currency, 'due' => $currency,
            'refunded' => $currency, 'tax' => '', 'saved' => '', 'link' => home_url( '/' ),
            'invoice_no' => 'PREVIEW-001', 'invoice_link' => '', 'lines' => array( array( 'Example item', $currency ) ),
            'owes' => true, 'points_text' => '50 points', 'balance_text' => '150 points',
            'plan' => TerminologyRegistry::singular( 'plan' ), 'granted' => '3 visits',
            'left' => '2 visits', 'ends' => wp_date( 'j M Y', time() + 90 * DAY_IN_SECONDS ),
            'booking' => 'PREVIEW-001', 'due_date' => wp_date( 'j M Y', time() + 10 * DAY_IN_SECONDS ),
            'window_end' => wp_date( 'j M Y', time() + 20 * DAY_IN_SECONDS ),
        );
    }
}
