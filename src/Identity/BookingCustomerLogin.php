<?php
namespace HVACB\Identity;

defined( 'ABSPATH' ) || exit;

/**
 * Customer-only WordPress sign-in after successful booking email verification.
 * A booking OTP NEVER authenticates a privileged WordPress account, including
 * staff, manager, owner, administrator, editors and other custom-capability roles.
 */
final class BookingCustomerLogin {
    private static function customer_user( $user ): bool {
        if ( ! $user instanceof \WP_User || ! $user->exists() ) { return false;
        }
        // Fail closed for all unexpected roles, capabilities and multisite super admins.
        if ( is_multisite() && is_super_admin( $user->ID ) ) { return false;
        }
        $roles = (array) $user->roles;
        if ( count( $roles ) !== 1 || ! in_array( $roles[0], array( 'subscriber', 'customer' ), true ) ) { return false;
        }
        foreach ( array(
            'manage_options', 'edit_users', 'promote_users', 'edit_posts',
            'publish_posts', 'manage_woocommerce', 'hvacb_manage_bookings',
            'hvacb_manage_settings', 'hvacb_manage_payments', 'hvacb_manage_rewards'
        ) as $cap ) {
            if ( user_can( $user, $cap ) ) { return false;
            }
        }
        return true;
    }

    /** Safe storefront prefill for an actual customer, never an employee. */
    public static function current(): ?array {
        if ( ! is_user_logged_in() ) { return null;
        }
        $user = wp_get_current_user();
        if ( ! self::customer_user( $user ) ) { return null;
        }
        $first = trim( (string) get_user_meta( $user->ID, 'first_name', true ) );
        $last = trim( (string) get_user_meta( $user->ID, 'last_name', true ) );
        $name = trim( $first . ' ' . $last );
        if ( '' === $name && ! get_user_meta( $user->ID, 'hvacb_booking_customer', true ) ) { $name = (string) $user->display_name;
        }
        return array( 'email' => sanitize_email( $user->user_email ), 'name' => $name );
    }

    /**
     * Called ONLY after EmailVerification::verify('booking') succeeded on
     * this browser. Never replace an existing logged-in session.
     */
    public static function after_verified( string $email ): array {
        $email = strtolower( sanitize_email( $email ) );
        if ( ! is_email( $email ) || ! \HVACB\Support\EmailVerification::is_verified( 'booking', $email ) ) {
            return array( 'signed_in' => false );
        }
        if ( is_user_logged_in() ) {
            $existing = wp_get_current_user();
            return array(
                'signed_in' => self::customer_user( $existing ) && 0 === strcasecmp( (string) $existing->user_email, $email ),
                'nonce' => wp_create_nonce( 'wp_rest' ),
            );
        }
        $id = (int) email_exists( $email );
        if ( $id ) {
            $user = get_userdata( $id );
            if ( ! self::customer_user( $user ) ) { return array( 'signed_in' => false );
            }
        } else {
            // The email was verified before registration; no guessed names,
            // staff roles or shared passwords. WordPress handles uniqueness.
            $login = 'hvacb_customer_' . bin2hex( random_bytes( 9 ) );
            $created = wp_insert_user( array(
                'user_login' => $login,
                'user_email' => $email,
                'user_pass' => wp_generate_password( 40, true, true ),
                'display_name' => 'Customer',
                'role' => 'subscriber',
            ) );
            if ( is_wp_error( $created ) ) {
                $id = (int) email_exists( $email );
                if ( ! $id || ! self::customer_user( get_userdata( $id ) ) ) { return array( 'signed_in' => false );
                }
            } else {
                $id = (int) $created;
                update_user_meta( $id, 'hvacb_booking_customer', 1 );
            }
        }
        $user = get_userdata( $id );
        if ( ! self::customer_user( $user ) ) { return array( 'signed_in' => false );
        }
        // Capture the exact logged-in cookie WordPress is issuing. During this
        // REST request, wp_set_auth_cookie() only queues Set-Cookie headers:
        // the new cookie is not yet in the incoming $_COOKIE collection.
        // Without this, wp_create_nonce() signs a different session token and
        // the next booking REST request fails with rest_cookie_invalid_nonce.
        $new_logged_in_cookie = '';
        $capture_cookie = static function ( $cookie ) use ( &$new_logged_in_cookie ) {
            $new_logged_in_cookie = (string) $cookie;
        };
        add_action( 'set_logged_in_cookie', $capture_cookie, 20, 1 );
        wp_set_current_user( $id );
        try {
            wp_set_auth_cookie( $id, true, is_ssl() );
        } finally {
            remove_action( 'set_logged_in_cookie', $capture_cookie, 20 );
        }
        do_action( 'wp_login', (string) $user->user_login, $user );

        // Generate the standard WordPress REST nonce from the newly issued
        // session cookie. Restore the request cookies immediately afterward.
        if ( '' === $new_logged_in_cookie ) {
            return array( 'signed_in' => false );
        }
        $had_cookie = array_key_exists( LOGGED_IN_COOKIE, $_COOKIE );
        $previous_cookie = $had_cookie ? $_COOKIE[ LOGGED_IN_COOKIE ] : null;
        try {
            $_COOKIE[ LOGGED_IN_COOKIE ] = $new_logged_in_cookie;
            $nonce = wp_create_nonce( 'wp_rest' );
        } finally {
            if ( $had_cookie ) {
                $_COOKIE[ LOGGED_IN_COOKIE ] = $previous_cookie;
            } else {
                unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
            }
        }
        return array( 'signed_in' => true, 'nonce' => $nonce );
    }
}
