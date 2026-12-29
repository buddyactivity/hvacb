<?php
namespace HVACB\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Tamper-proof, expiring links that identify a booking without exposing an
 * email address in the URL.
 *
 * A token is base64url( "<booking ref>|<purpose>|<expiry>" ) . "." . HMAC-SHA256.
 * The booking reference is the public booking ID (not the database ID). The
 * email address is looked up on the server from that booking, so the link
 * carries no personal data and cannot be edited to point at someone else.
 */
final class SignedLink {
    /** @param int $ttl seconds; default 90 days */
    public static function make( string $booking_ref, string $purpose, int $ttl = 7776000 ): string {
        $booking_ref = str_replace( '|', '', $booking_ref );
        $purpose = sanitize_key( $purpose );
        $payload = $booking_ref . '|' . $purpose . '|' . ( time() + max( 60, $ttl ) );
        return self::b64( $payload ) . '.' . hash_hmac( 'sha256', $payload, self::key() );
    }

    /** @return string|null the booking reference when the token is genuine, unexpired and for this purpose */
    public static function verify( string $token, string $purpose ): ?string {
        $parts = explode( '.', $token, 2 );
        if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) { return null;
        }

        $payload = self::unb64( $parts[0] );
        if ( '' === $payload ) { return null;
        }
        if ( ! hash_equals( hash_hmac( 'sha256', $payload, self::key() ), $parts[1] ) ) { return null;
        }

        $fields = explode( '|', $payload );
        if ( 3 !== count( $fields ) ) { return null;
        }
        list( $ref, $token_purpose, $expires ) = $fields;
        if ( $token_purpose !== sanitize_key( $purpose ) ) { return null;
        }
        if ( (int) $expires < time() ) { return null;
        }

        return '' === $ref ? null : $ref;
    }

    private static function key(): string {
        return wp_salt( 'auth' ) . '|hvacb-signed-link';
    }

    private static function b64( string $value ): string {
        return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
    }

    private static function unb64( string $value ): string {
        $decoded = base64_decode( strtr( $value, '-_', '+/' ), true );
        return false === $decoded ? '' : $decoded;
    }
}
