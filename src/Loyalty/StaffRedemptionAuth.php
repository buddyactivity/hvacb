<?php
namespace HVACB\Loyalty;

use HVACB\Catalogue\LineResolver;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\RewardsService;
use HVACB\Support\EmailVerification;

defined( 'ABSPATH' ) || exit;

/**
 * Staff-assisted myCred redemption. Only an explicitly authorized finance/
 * rewards operator may spend a customer's points, and only after the customer
 * approves exact points + native product selection by emailed code.
 *
 * The checkout authorization token is single-use, reserved under a DB lock.
 * No separate points ledger: BookingService still uses RedemptionPipeline.
 */
final class StaffRedemptionAuth {
    const PURPOSE = 'staff_redeem';
    const TTL = 600;

    public static function register(): void {
        add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
    }

    public static function permitted(): bool {
        return is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' ) &&
            current_user_can( 'hvacb_manage_rewards' ) &&
            RewardsService::balance_redeem_enabled() &&
            RewardsService::redeem_channel_allows( true );
    }

    public static function routes(): void {
        foreach ( array( 'request' => 'request', 'verify' => 'verify' ) as $route => $method ) {
            register_rest_route( HVACB_REST_NAMESPACE, '/staff-redemption/' . $route, array(
                'methods' => 'POST',
                'callback' => array( __CLASS__, $method ),
                'permission_callback' => array( __CLASS__, 'permitted' ),
            ) );
        }
    }

    private static function intent( array $items ) {
        if ( ! $items || count( $items ) > 8 ) { return new \WP_Error( 'invalid_cart', 'Choose between one and eight bookable items.' );
        }
        $resolver = new LineResolver();
        $list = array();
        foreach ( $items as $item ) {
            if ( ! is_array( $item ) ) { return new \WP_Error( 'invalid_cart', 'Invalid item selection.' );
            }
            $product = absint( $item['product_id'] ?? 0 );
            $variation = absint( $item['variant_id'] ?? 0 );
            $qty = absint( $item['quantity'] ?? 0 );
            if ( $qty < 1 || $qty > 99 ) { return new \WP_Error( 'invalid_cart', 'Invalid quantity.' );
            }
            $resolved = $resolver->resolve( array( 'product_id' => $product, 'variant_id' => $variation, 'quantity' => $qty ) );
            if ( is_wp_error( $resolved ) ) { return $resolved;
            }
            if ( 'subscription' === (string) $resolved['pricing_mode'] ||
                'estimate' === (string) $resolved['pricing_mode'] ) {
                return new \WP_Error( 'no_recurring_redemption', 'Staff point spending requires a fixed-price, one-time service.' );
            }
            $list[] = array( $product, $variation, $qty );
        }
        usort( $list, static function ( $a, $b ) { return $a <=> $b; } );
        return hash( 'sha256', wp_json_encode( $list ) );
    }

    private static function key( string $purpose, string $subject ): string {
        return 'hvacb_sr_' . substr( hash_hmac( 'sha256', $purpose . '|' . $subject, wp_salt( 'auth' ) ), 0, 40 );
    }

    public static function request( \WP_REST_Request $req ) {
        if ( ! self::permitted() ) { return new \WP_Error( 'forbidden', 'Not permitted.', array( 'status' => 403 ) );
        }
        $input = (array) $req->get_json_params();
        $email = strtolower( trim( sanitize_email( (string) ( $input['email'] ?? '' ) ) ) );
        $points = absint( $input['points'] ?? 0 );
        if ( ! is_email( $email ) || $points < 1 || $points > 200000 ) { return new \WP_Error( 'invalid_request', 'Enter a valid customer email and points amount.', array( 'status' => 400 ) );
        }
        $fingerprint = self::intent( (array) ( $input['items'] ?? array() ) );
        if ( is_wp_error( $fingerprint ) ) { return $fingerprint;
        }
        $uid = ( new CustomerDirectory() )->user_id_for_email( $email );
        if ( ! $uid || (int) Services::ledger()->balance( $uid ) < $points ) {
            return new \WP_Error( 'points_unavailable', 'Customer points account or requested balance unavailable.', array( 'status' => 409 ) );
        }
        $subject = get_current_user_id() . '|' . $email;
        // Human-readable summary from trusted native FluentCart variation data,
        // never client-supplied item names or price statements.
        $names = array();
        $resolver = new LineResolver();
        foreach ( (array) $input['items'] as $selected ) {
            $line = $resolver->resolve( (array) $selected );
            if ( is_wp_error( $line ) ) { return $line;
            }
            $names[] = (string) $line['name'];
        }
        $services = substr( implode( ', ', array_unique( $names ) ), 0, 115 );
        $context = sprintf( 'Approve use of exactly %d loyalty points for: %s. Only share this code if YOU asked the staff member to redeem these points for these services.', $points, $services );
        $result = EmailVerification::send( self::PURPOSE, $email, $context );
        if ( is_wp_error( $result ) ) { return $result;
        }
        set_transient( self::key( 'pending', $subject ), array(
            'actor' => get_current_user_id(), 'email' => $email, 'points' => $points, 'cart' => $fingerprint,
        ), self::TTL );
        return rest_ensure_response( array( 'sent' => true, 'masked_email' => (string) $result['masked_email'] ) );
    }

    public static function verify( \WP_REST_Request $req ) {
        if ( ! self::permitted() ) { return new \WP_Error( 'forbidden', 'Not permitted.', array( 'status' => 403 ) );
        }
        $data = (array) $req->get_json_params();
        $email = strtolower( trim( sanitize_email( (string) ( $data['email'] ?? '' ) ) ) );
        $subject = get_current_user_id() . '|' . $email;
        $intent = get_transient( self::key( 'pending', $subject ) );
        if ( ! is_array( $intent ) || (int) $intent['actor'] !== get_current_user_id() ) {
            return new \WP_Error( 'authorization_expired', 'Request a fresh customer code.', array( 'status' => 403 ) );
        }
        $verified = EmailVerification::verify( self::PURPOSE, $email, (string) ( $data['code'] ?? '' ) );
        if ( is_wp_error( $verified ) ) { return $verified;
        }
        EmailVerification::consume( self::PURPOSE, $email );
        delete_transient( self::key( 'pending', $subject ) );
        $token = bin2hex( random_bytes( 24 ) );
        set_transient( self::key( 'use', $token ), $intent, self::TTL );
        return rest_ensure_response( array( 'authorized' => true, 'token' => $token ) );
    }

    /** Atomically claim BEFORE the booking is written; failure requires a fresh code. */
    public static function claim( string $token, string $email, int $points, array $items, int $actor ) {
        if ( ! self::permitted() || $actor !== get_current_user_id() ||
            ! preg_match( '/^[a-f0-9]{48}$/D', $token ) ) {
            return new \WP_Error( 'staff_redemption_unauthorized', 'A fresh customer-authorized points code is required.', array( 'status' => 403 ) );
        }
        $cart = self::intent( $items );
        if ( is_wp_error( $cart ) ) { return $cart;
        }
        $email = strtolower( trim( sanitize_email( $email ) ) );
        $k = self::key( 'use', $token );
        global $wpdb;
        $lock = substr( $wpdb->prefix . 'hvacb_staff_redemption_' . substr( $token, 0, 23 ), 0, 64 );
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
            return new \WP_Error( 'staff_redemption_busy', 'Authorization is in use.', array( 'status' => 409 ) );
        }
        try {
            $stored = get_transient( $k );
            if ( ! is_array( $stored ) || (int) $stored['actor'] !== $actor ||
                (string) $stored['email'] !== $email || (int) $stored['points'] !== $points ||
                ! hash_equals( (string) $stored['cart'], (string) $cart ) ) {
                return new \WP_Error( 'staff_redemption_changed', 'Customer authorization does not match the points, email or chosen services.', array( 'status' => 403 ) );
            }
            delete_transient( $k );
            $uid = ( new CustomerDirectory() )->user_id_for_email( $email );
            return $uid > 0 ? $uid : new \WP_Error( 'customer_missing', 'Customer points account not found.', array( 'status' => 403 ) );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }
}
