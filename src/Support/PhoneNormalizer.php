<?php
namespace HVACB\Support;

use HVACB\Core\RegionProfile;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Canonical phone-number storage for HVACB.
 *
 * Storage format is E.164-style: +<country code><national number>.
 * A number typed without a country code is read as a number of the business's
 * own country (chosen by the owner, see RegionProfile). Numbers that carry a
 * country code (+ or 00) are always kept as given.
 */
final class PhoneNormalizer {

    /** Dialling rules for the business's country, or for an explicit country code (digits, e.g. '91'). */
    private static function rules( $default_country_code ): array {
        $rules = array( 'dial' => '91', 'trunk' => '0', 'len' => 10, 'mobile' => '/^[6-9]\d{9}$/' );
        try {
            $pack = RegionProfile::get();
            if ( null !== $default_country_code && '' !== (string) $default_country_code && (string) $default_country_code !== (string) $pack['dial'] ) {
                foreach ( RegionProfile::data() as $code => $candidate ) {
                    if ( (string) ( $candidate['dial'] ?? '' ) === (string) $default_country_code ) { $pack = RegionProfile::get( $code ); break; }
                }
            }
            if ( '' !== (string) $pack['dial'] ) {
                $rules = array( 'dial' => (string) $pack['dial'], 'trunk' => (string) $pack['trunk'], 'len' => (int) $pack['national_len'], 'mobile' => (string) $pack['mobile'] );
            }
        } catch ( \Throwable $e ) {
            // Fall back to the previous default (India).
        }
        if ( null !== $default_country_code && '' !== (string) $default_country_code && (string) $default_country_code !== $rules['dial'] ) {
            $rules = array( 'dial' => (string) $default_country_code, 'trunk' => '', 'len' => 0, 'mobile' => '' );
        }
        return $rules;
    }

    public static function normalize( $phone, ?string $default_country_code = null ): string {
        $phone = trim( (string) $phone );
        if ( $phone === '' ) { return '';
        }

        if ( strpos( $phone, '00' ) === 0 ) { $phone = '+' . substr( $phone, 2 );
        }

        $has_plus = strpos( $phone, '+' ) === 0;
        $digits = preg_replace( '/\D+/', '', $phone );
        if ( ! $digits ) { return '';
        }

        $r = self::rules( $default_country_code );
        $dial = $r['dial'];

        if ( ! $has_plus && $r['len'] > 0 ) {
            $national = $digits;
            if ( '' !== $r['trunk'] && strlen( $national ) === $r['len'] + strlen( $r['trunk'] ) && strpos( $national, $r['trunk'] ) === 0 ) {
                $national = substr( $national, strlen( $r['trunk'] ) );
            }
            if ( strlen( $national ) === $r['len'] ) { return '+' . $dial . $national;
            }
            if ( strlen( $digits ) === $r['len'] + strlen( $dial ) && strpos( $digits, $dial ) === 0 ) { return '+' . $digits;
            }
        }

        if ( $has_plus ) { return '+' . $digits;
        }
        if ( strlen( $digits ) > 10 ) { return '+' . $digits;
        }
        return '+' . $dial . $digits;
    }

    /**
     * Validate a canonical mobile number for messaging use.
     * A number of the business's own country must match that country's mobile
     * pattern. A number that carries another country code is accepted within
     * the normal E.164 digit-length envelope.
     */
    public static function is_valid( $phone, ?string $default_country_code = null ): bool {
        $phone = trim( (string) $phone );
        if ( $phone === '' ) { return false;
        }

        $normalized = self::normalize( $phone, $default_country_code );
        if ( $normalized === '' ) { return false;
        }

        $r = self::rules( $default_country_code );
        if ( '' !== $r['mobile'] && strpos( $normalized, '+' . $r['dial'] ) === 0 ) {
            $national = substr( $normalized, strlen( $r['dial'] ) + 1 );
            return 1 === @preg_match( $r['mobile'], $national );
        }

        $digits = preg_replace( '/\D+/', '', $normalized );
        return strlen( $digits ) >= 8 && strlen( $digits ) <= 15;
    }
}
