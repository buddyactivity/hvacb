<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * "Reward your best customers": one verified event, fired once per customer.
 *
 * The event is "this customer has just been refreshed and their total paid spend
 * has reached the owner's VIP threshold". It fires MailerPress's custom trigger
 * for the one linked, owner-approved workflow, and only when the customer is
 * subscribed and verified, has no open complaint, and has not been recognised
 * before. It invents no reward, creates no campaign and never runs for a
 * program the owner has not switched on.
 */
final class VipRecognition {
    const HOOK = 'mailerpress_custom_hvacb_vip_recognised';
    const SEEN = 'hvacb_vip_recognised_v1';

    public static function register(): void {
        // MarketingSync::refresh() runs at priority 10 and has written the customer by now.
        add_action( 'hvacb_marketing_refresh', array( __CLASS__, 'on_refreshed' ), 20, 1 );
    }

    /** Pure: has this spend reached the threshold? A zero threshold never qualifies. */
    public static function qualifies( float $spend, float $threshold ): bool {
        return $threshold > 0 && $spend >= $threshold;
    }

    /** Pure: one stable key per customer, so the address itself is not stored. */
    public static function key( string $email ): string {
        return substr( hash( 'sha256', strtolower( trim( $email ) ) ), 0, 20 );
    }

    public static function seen( string $email ): bool {
        $all = get_option( self::SEEN, array() );
        return is_array( $all ) && isset( $all[ self::key( $email ) ] );
    }

    private static function mark( string $email ): void {
        $all = get_option( self::SEEN, array() );
        $all = is_array( $all ) ? $all : array();
        $all[ self::key( $email ) ] = current_time( 'Y-m-d' );
        update_option( self::SEEN, $all, false );
    }

    private static function spend_of( string $email ): float {
        global $wpdb;
        $contact = $wpdb->prefix . 'mailerpress_contact';
        $fields  = $wpdb->prefix . 'mailerpress_contact_custom_fields';
        $id      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT contact_id FROM {$contact} WHERE email=%s", $email ) );
        if ( $id < 1 ) { return 0.0;
        }
        return (float) $wpdb->get_var( $wpdb->prepare(
            "SELECT field_value FROM {$fields} WHERE contact_id=%d AND field_key='total_spend_received'", $id
        ) );
    }

    private static function listener_attached(): bool {
        return class_exists( '\MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger' )
            && false !== has_action( self::HOOK, array(
                \MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger::class, 'handleCustomHook',
            ) );
    }

    public static function on_refreshed( $email ): void {
        $email = strtolower( trim( (string) $email ) );
        if ( ! is_email( $email ) || ! MarketingSync::active() || ! MarketingPrograms::requested( 'vip' ) ) { return;
        }
        if ( 'active' !== (string) MarketingPrograms::status( 'vip' )['state'] ) { return;
        }
        $threshold = (float) ( AudienceEngine::config()['vip_spend'] ?? 0 );
        if ( ! self::qualifies( self::spend_of( $email ), $threshold ) || self::seen( $email ) ) { return;
        }
        $contact = MarketingSync::state_for( $email );
        if ( empty( $contact['subscribed'] ) || empty( $contact['verified'] ) ) { return;
        }
        if ( EngagementCoordinator::marketing_recovery_pause( $email ) || ! self::listener_attached() ) { return;
        }
        // Remember first, so a retry can never send a second recognition email.
        self::mark( $email );
        do_action( self::HOOK, $email );
    }
}
