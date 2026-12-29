<?php
namespace HVACB\Reputation;

use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Single review URL authority: the business profile. Reputation stores only invitation policy. */
final class Settings {
    const OPTION = 'hvacb_reputation_settings';

    public static function get(): array {
        $raw = get_option( self::OPTION, array() );
        $raw = is_array( $raw ) ? $raw : array();
        return array(
            'enabled' => ! empty( $raw['enabled'] ) ? 1 : 0,
        );
    }

    public static function google_url(): string {
        $url = (string) BusinessContext::get()->getGoogleBusinessProfileUrl();
        return self::valid_google_url( $url ) ? esc_url_raw( $url ) : '';
    }

    public static function valid_google_url( string $url ): bool {
        if ( '' === $url || strlen( $url ) > 500 ) { return false;
        }
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || strtolower( (string) ( $parts['scheme'] ?? '' ) ) !== 'https' ) { return false;
        }
        if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) { return false;
        }
        $host = strtolower( (string) ( $parts['host'] ?? '' ) );
        return (bool) preg_match( '/^(?:(?:www\.)?google\.(?:com|co\.[a-z]{2}|[a-z]{2,3})|g\.page|maps\.app\.goo\.gl)$/D', $host );
    }

    public static function save_google_url( string $url ): bool {
        $url = trim( $url );
        if ( '' !== $url && ! self::valid_google_url( $url ) ) { return false;
        }
        global $wpdb;
        $id = (int) BusinessContext::business_id();
        if ( $id < 1 ) { return false;
        }
        return false !== $wpdb->update(
            $wpdb->prefix . 'hvacb_businesses',
            array( 'google_business_profile_url' => esc_url_raw( $url ), 'updated_at' => current_time( 'mysql', true ) ),
            array( 'id' => $id ),
            array( '%s', '%s' ),
            array( '%d' )
        );
    }
}
