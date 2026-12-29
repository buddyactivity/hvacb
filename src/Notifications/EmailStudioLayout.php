<?php
/**
 * The shell for Email Studio previews. It is the same shell the real emails are sent in, so what the owner sees is
 * what the customer gets. No sending hooks and no WordPress options: the caller supplies resolved business identity
 * and an already-built message.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailStudioLayout {
    private static function topic( string $key ): string {
        if ( 0 === strpos( $key, 'account.' ) || 0 === strpos( $key, 'loyalty.' ) ) { return 'REWARDS';
        }
        if ( 0 === strpos( $key, 'plan.' ) ) { return 'SERVICE PLAN';
        }
        if ( preg_match( '/^booking\.(invoice|payment_|refunded)/', $key ) ) { return 'PAYMENT';
        }
        // Appointment, reservation, lesson, order, enquiry, etc. follows the site's vocabulary.
        return strtoupper( (string) \HVACB\Core\TerminologyRegistry::singular( 'booking' ) ) . ' UPDATE';
    }

    public static function wrap( array $brand, string $key, string $subject, string $body_html ): string {
        if ( '' === trim( (string) ( $brand['name'] ?? '' ) ) ) {
            $brand['name'] = (string) get_bloginfo( 'name' );
        }
        $logo = (string) ( $brand['logo'] ?? '' );
        $brand['logo'] = $logo && wp_http_validate_url( $logo ) ? $logo : '';
        $site = (string) ( $brand['website'] ?? home_url( '/' ) );
        $brand['website'] = wp_http_validate_url( $site ) ? $site : '';
        return TransactionalLayout::wrap( $brand, $subject, $body_html, array( 'eyebrow' => self::topic( $key ) ) );
    }
}
