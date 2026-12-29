<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * "Promote services and offers": one verified event, fired once per customer per offer.
 *
 * The event is "this opted-in customer has just been refreshed and has not yet been
 * sent the current offer". It fires MailerPress's custom trigger for the one linked,
 * owner-approved workflow, and only when the customer is subscribed and verified and
 * has no open complaint. The offer itself is written in the approved email; HVACB
 * invents no terms. Starting a new offer means changing the offer id, which lets each
 * customer receive the new one once. It never runs for a program the owner has not
 * switched on.
 */
final class PromotionOffer {
    const HOOK     = 'mailerpress_custom_hvacb_promotion_offer';
    const SEEN     = 'hvacb_promotion_offer_seen_v1';
    const OFFER_ID = 'hvacb_promotion_offer_id_v1';

    public static function register(): void {
        // MarketingSync::refresh() runs at priority 10 and has written the customer by now.
        add_action( 'hvacb_marketing_refresh', array( __CLASS__, 'on_refreshed' ), 25, 1 );
    }

    /** The current offer's id. Change it to send a new offer once to everyone eligible. */
    public static function offer_id(): string {
        $id = sanitize_key( (string) get_option( self::OFFER_ID, 'offer-1' ) );
        return '' === $id ? 'offer-1' : $id;
    }

    /** Pure: one stable key per customer and offer, so the address itself is not stored. */
    public static function key( string $offer, string $email ): string {
        return substr( hash( 'sha256', strtolower( trim( $offer ) ) . '|' . strtolower( trim( $email ) ) ), 0, 20 );
    }

    public static function seen( string $email ): bool {
        $all = get_option( self::SEEN, array() );
        return is_array( $all ) && isset( $all[ self::key( self::offer_id(), $email ) ] );
    }

    private static function mark( string $email ): void {
        $all = get_option( self::SEEN, array() );
        $all = is_array( $all ) ? $all : array();
        $all[ self::key( self::offer_id(), $email ) ] = current_time( 'Y-m-d' );
        update_option( self::SEEN, $all, false );
    }

    private static function listener_attached(): bool {
        return class_exists( '\MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger' )
            && false !== has_action( self::HOOK, array(
                \MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger::class, 'handleCustomHook',
            ) );
    }

    public static function on_refreshed( $email ): void {
        $email = strtolower( trim( (string) $email ) );
        if ( ! is_email( $email ) || ! MarketingSync::active() || ! MarketingPrograms::requested( 'promotions' ) ) { return;
        }
        if ( 'active' !== (string) MarketingPrograms::status( 'promotions' )['state'] || self::seen( $email ) ) { return;
        }
        $contact = MarketingSync::state_for( $email );
        if ( empty( $contact['subscribed'] ) || empty( $contact['verified'] ) ) { return;
        }
        if ( EngagementCoordinator::marketing_recovery_pause( $email ) || ! self::listener_attached() ) { return;
        }
        // Remember first, so a retry can never send the same offer twice.
        self::mark( $email );
        do_action( self::HOOK, $email );
    }
}
