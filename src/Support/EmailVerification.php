<?php
namespace HVACB\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Browser- and purpose-bound email challenges. Sent with wp_mail on purpose: a security code must never depend on a marketing tool. No email alone can convey a
 * verified identity to a second browser or to a different WordPress actor.
 */
final class EmailVerification {
    const CODE_TTL = 600;
    const VERIFIED_TTL = 600;
    const SEND_COOLDOWN = 45;
    const MAX_ATTEMPTS = 5;
    const COOKIE = 'hvacb_identity_device';

    private static function browser( $create = false ) {
        $id = isset( $_COOKIE[self::COOKIE] ) ? (string) wp_unslash( $_COOKIE[self::COOKIE] ) : '';
        if ( preg_match( '/^[a-f0-9]{48}$/D', $id ) ) { return $id;
        }
        if ( ! $create || headers_sent() ) { return '';
        }
        $id = bin2hex( random_bytes( 24 ) );
        $path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        setcookie( self::COOKIE, $id, array(
            'expires' => time() + DAY_IN_SECONDS,
            'path' => $path ?: '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ) );
        $_COOKIE[self::COOKIE] = $id;
        return $id;
    }

    private static function key( $type, $purpose, $email, $browser ) {
        $actor = get_current_user_id();
        $business = (int) get_option( 'hvacb_business_id', 1 );
        return 'hvacb_ev_' . $type . '_' . substr( hash_hmac( 'sha256',
            $business . '|' . $actor . '|' . $purpose . '|' . strtolower( $email ) . '|' . $browser,
            wp_salt( 'auth' ) ), 0, 38 );
    }

    /**
     * Public visitors are limited per shop IP and per email. A signed-in team member is limited per
     * account instead of per IP, with a larger allowance, so a front desk sharing one IP is not locked out.
     * The per-email limit always applies, so one customer's inbox cannot be flooded.
     */
    private static function limited( $purpose, $email, $limit, $window ) {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
        $team = is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' );
        $checks = array(
            $team ? array( 'user|' . get_current_user_id(), $limit * 10 ) : array( 'ip|' . $ip, $limit ),
            array( 'email|' . strtolower( $email ), $limit ),
        );
        foreach ( $checks as $check ) {
            $key = 'hvacb_evr_' . substr( hash_hmac( 'sha256', $purpose . '|' . $check[0], wp_salt( 'nonce' ) ), 0, 38 );
            $number = (int) get_transient( $key );
            if ( $number >= $check[1] ) { return true;
            }
            set_transient( $key, $number + 1, $window );
        }
        return false;
    }

    public static function send( $purpose, $email, $context = '' ) {
        $purpose = sanitize_key( $purpose );
        $email = sanitize_email( $email );
        if ( ! $purpose || ! is_email( $email ) ) { return new \WP_Error( 'invalid_email', 'Enter a valid email address.', array( 'status' => 400 ) );
        }
        $browser = self::browser( true );
        if ( ! $browser ) { return new \WP_Error( 'browser_required', 'Please enable cookies and try again.', array( 'status' => 403 ) );
        }
        $cd = self::key( 'cd', $purpose, $email, $browser );
        if ( get_transient( $cd ) || self::limited( $purpose, $email, 12, HOUR_IN_SECONDS ) ) {
            return new \WP_Error( 'otp_cooldown', 'Please try again later.', array( 'status' => 429 ) );
        }
        $code = (string) random_int( 100000, 999999 );
        $salt = bin2hex( random_bytes( 16 ) );
        $code_key = self::key( 'code', $purpose, $email, $browser );
        set_transient( $code_key, array( 'hash' => hash_hmac( 'sha256', $code, $salt ), 'salt' => $salt, 'tries' => 0 ), self::CODE_TTL );
        delete_transient( self::key( 'ok', $purpose, $email, $browser ) );
        set_transient( $cd, 1, self::SEND_COOLDOWN );
        $business = (string) \HVACB\Core\BusinessContext::get()->getName();
        $message = sprintf( "Your verification code is %s. It expires in 10 minutes. If you did not request this code, ignore this message.", $code );
        // Only the dedicated, authorization-checked staff redemption route may
        // include a context naming the exact requested points and services.
        if ( 'staff_redeem' === $purpose && '' !== trim( (string) $context ) ) {
            $message .= "\n\n" . substr( sanitize_text_field( (string) $context ), 0, 280 );
        }
        $sent = wp_mail( $email, $business . ' — verification code', $message );
        if ( ! $sent ) {
            delete_transient( $code_key );
            return new \WP_Error( 'delivery_failed', 'Could not deliver a code right now.', array( 'status' => 503 ) );
        }
        return array( 'sent' => true, 'masked_email' => self::mask_email( $email ) );
    }

    public static function verify( $purpose, $email, $code ) {
        $purpose = sanitize_key( $purpose );
        $email = sanitize_email( $email );
        $code = (string) $code;
        $browser = self::browser();
        if ( ! $browser || ! $purpose || ! is_email( $email ) || ! preg_match( '/^[0-9]{6}$/D', $code ) ) {
            return new \WP_Error( 'invalid_code', 'Code invalid or expired.', array( 'status' => 400 ) );
        }
        $key = self::key( 'code', $purpose, $email, $browser );
        $stored = get_transient( $key );
        if ( ! is_array( $stored ) || (int) ( $stored['tries'] ?? 0 ) >= self::MAX_ATTEMPTS ) {
            return new \WP_Error( 'invalid_code', 'Code invalid or expired.', array( 'status' => 400 ) );
        }
        $match = hash_equals( (string) $stored['hash'], hash_hmac( 'sha256', $code, (string) $stored['salt'] ) );
        if ( ! $match ) {
            $stored['tries']++;
            if ( $stored['tries'] >= self::MAX_ATTEMPTS ) { delete_transient( $key );
            } else { set_transient( $key, $stored, self::CODE_TTL );
            }
            return new \WP_Error( 'invalid_code', 'Code invalid or expired.', array( 'status' => 400 ) );
        }
        delete_transient( $key );
        set_transient( self::key( 'ok', $purpose, $email, $browser ), 1, self::VERIFIED_TTL );
        return array( 'verified' => true );
    }

    public static function is_verified( $purpose, $email ) {
        $browser = self::browser();
        return $browser && (bool) get_transient( self::key( 'ok', sanitize_key( $purpose ), sanitize_email( $email ), $browser ) );
    }

    public static function consume( $purpose, $email ) {
        $browser = self::browser();
        if ( ! $browser ) { return;
        }
        delete_transient( self::key( 'ok', sanitize_key( $purpose ), sanitize_email( $email ), $browser ) );
    }

    public static function mask_email( $email ) {
        $email = sanitize_email( $email );
        $at = strpos( $email, '@' );
        if ( false === $at || $at < 1 ) { return '';
        }
        return substr( $email, 0, 1 ) . str_repeat( '*', max( 1, $at - 1 ) ) . substr( $email, $at );
    }
}
