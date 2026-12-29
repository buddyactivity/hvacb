<?php
/**
 * "Stop sending me these emails."
 *
 * Covers the non-essential emails HVACB sends by itself, one preference per
 * kind: 'reminders' for the service reminder, 'followups' for the review
 * follow-up. The kind is part of the identifier, so stopping one never stops
 * the other. (The class name predates the second kind; renaming it is a tidy-up
 * for a checkout, not a behaviour change.)
 *
 * These are transactional, so they carry no marketing unsubscribe link.
 * A customer still has to be able to stop it, and this is that: a one-line link
 * in the email, a page that asks them to confirm, and a stored preference the
 * sender checks before every send.
 *
 * No email address ever appears in the link. The identifier is an HMAC of the
 * address, so the link cannot be read back into an address, and the stored
 * preference is keyed by the same value.
 *
 * The link asks for confirmation rather than acting on the GET. Mail scanners
 * and inbox previews follow links, and a scanner must not be able to silently
 * stop a customer's reminders.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

final class ServiceReminderOptOut {

    const OPTION = 'hvacb_service_reminder_optout_v1';
    const QUERY  = 'hvacb_stop_reminders';
    const ACTION = 'hvacb_stop_service_reminders';

    /** The kinds of email a customer can stop, each with its own preference. */
    const SCOPES = array( 'reminders', 'followups' );

    public static function register(): void {
        add_action( 'template_redirect', array( __CLASS__, 'maybe_show_page' ), 1 );
        add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'handle_post' ) );
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_post' ) );
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 12 );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }
        wp_register_ability( 'hvacb-marketing/check-service-reminder-optout', array(
            'label'       => 'Self-test the customer opt-out',
            'description' => 'Runs the opt-out round trip with an address that cannot belong to a customer, then '
                . 'removes its own entry. Also proves that stopping one kind of email does not stop the other. '
                . 'It writes and deletes one row in its own option and touches nothing else.',
            'category'    => 'hvacb-marketing',
            'permission_callback' => static function (): bool {
                return current_user_can( 'hvacb_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::smoke();
            },
            'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai'     => array(
                    'tab_group'       => 'other',
                    'sub_group'       => 'hvacb-marketing',
                    'sub_group_label' => 'HVACB Marketing',
                ),
                'mcp'         => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }

    public static function scope( string $scope ): string {
        return in_array( $scope, self::SCOPES, true ) ? $scope : 'reminders';
    }

    /**
     * The identifier for one address and one kind of email. One way only: it
     * cannot be read back into an address, and two kinds never collide.
     */
    public static function id_for( string $email, string $scope = 'reminders' ): string {
        $email = strtolower( trim( $email ) );
        if ( '' === $email ) {
            return '';
        }
        $message = 'service-reminder-optout|' . self::scope( $scope ) . '|' . $email;
        return substr( hash_hmac( 'sha256', $message, wp_salt( 'nonce' ) ), 0, 40 );
    }

    public static function valid_id( string $id ): bool {
        return 1 === preg_match( '/^[a-f0-9]{40}$/D', $id );
    }

    /** @return array<string,string> identifier => UTC datetime it was recorded. */
    public static function all(): array {
        $rows = get_option( self::OPTION, array() );
        if ( ! is_array( $rows ) ) {
            return array();
        }
        $out = array();
        foreach ( $rows as $id => $at ) {
            $id = (string) $id;
            if ( self::valid_id( $id ) ) {
                $out[ $id ] = (string) $at;
            }
        }
        return $out;
    }

    public static function opted_out( string $email, string $scope = 'reminders' ): bool {
        $id = self::id_for( $email, $scope );
        return '' !== $id && isset( self::all()[ $id ] );
    }

    /** Idempotent: recording an identifier twice changes nothing. */
    public static function record( string $id ): bool {
        if ( ! self::valid_id( $id ) ) {
            return false;
        }
        $rows = self::all();
        if ( isset( $rows[ $id ] ) ) {
            return true;
        }
        $rows[ $id ] = current_time( 'mysql', true );
        return (bool) update_option( self::OPTION, $rows, false );
    }

    public static function forget( string $id ): bool {
        $rows = self::all();
        if ( ! isset( $rows[ $id ] ) ) {
            return true;
        }
        unset( $rows[ $id ] );
        return (bool) update_option( self::OPTION, $rows, false );
    }

    /**
     * The link that goes in the email. Carries the identifier, which holds no
     * address, and the kind, which only decides the wording on the page.
     */
    public static function link( string $email, string $scope = 'reminders' ): string {
        $scope = self::scope( $scope );
        $id    = self::id_for( $email, $scope );
        if ( '' === $id ) {
            return '';
        }
        return add_query_arg(
            array(
                self::QUERY => $id,
                'k'         => $scope,
            ),
            home_url( '/' )
        );
    }

    private static function requested_id(): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recorded -- a link from an email carries no nonce; nothing is changed on this request.
        $id = isset( $_GET[ self::QUERY ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::QUERY ] ) ) : '';
        return self::valid_id( $id ) ? $id : '';
    }

    private static function requested_scope(): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recorded -- a link from an email carries no nonce; this only picks the wording.
        $raw = isset( $_GET['k'] ) ? sanitize_key( wp_unslash( (string) $_GET['k'] ) ) : '';
        return self::scope( $raw );
    }

    /** The confirmation page. Nothing is recorded by opening it. */
    public static function maybe_show_page(): void {
        $id = self::requested_id();
        if ( '' === $id ) {
            return;
        }
        self::page( $id, false, self::requested_scope() );
    }

    public static function handle_post(): void {
        $id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['id'] ) ) : '';
        if ( ! self::valid_id( $id ) ) {
            wp_safe_redirect( home_url( '/' ) );
            exit;
        }
        $scope = isset( $_POST['k'] ) ? self::scope( sanitize_key( wp_unslash( (string) $_POST['k'] ) ) ) : 'reminders';
        self::record( $id );
        self::page( $id, true, $scope );
    }

    private static function page( string $id, bool $done, string $scope = 'reminders' ): void {
        $business = (string) ( \HVACB\Storefront\Brand::get()['name'] ?? get_bloginfo( 'name' ) );
        $scope    = self::scope( $scope );
        $followup = 'followups' === $scope;
        $title    = $done
            ? ( $followup ? __( 'Review requests stopped', 'hvacb' ) : __( 'Service reminders stopped', 'hvacb' ) )
            : ( $followup ? __( 'Stop review requests?', 'hvacb' ) : __( 'Stop service reminders?', 'hvacb' ) );
        $done_line = $followup
            ? __( 'Done. We will not ask you to review a job again.', 'hvacb' )
            : __( 'Done. We will not send you reminders about your next service.', 'hvacb' );
        $ask_line  = $followup
            ? __( 'We will stop asking you to share your experience after a job.', 'hvacb' )
            : __( 'We will stop telling you when your next service is due.', 'hvacb' );
        $button    = $followup
            ? __( 'Yes, stop these requests', 'hvacb' )
            : __( 'Yes, stop these reminders', 'hvacb' );
        nocache_headers();
        header( 'Content-Type: text/html; charset=utf-8' );
        header( 'X-Robots-Tag: noindex, nofollow', true );
        echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8">';
        echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<meta name="robots" content="noindex,nofollow">';
        echo '<title>' . esc_html( $title ) . '</title></head>';
        echo '<body style="margin:0;background:#F4F5F7;font:16px/1.6 -apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1A2230">';
        echo '<div style="max-width:560px;margin:48px auto;padding:0 16px">';
        echo '<div style="background:#fff;border:1px solid #E6E8EC;border-radius:12px;padding:28px">';
        echo '<h1 style="margin:0 0 12px;font-size:22px;color:#0F172A">' . esc_html( $title ) . '</h1>';
        if ( $done ) {
            echo '<p style="margin:0 0 8px">' . esc_html( $done_line ) . '</p>';
            echo '<p style="margin:0;color:#5B6472">' . esc_html__( 'You will still get the emails you need about a booking you make, such as a confirmation or a receipt.', 'hvacb' ) . '</p>';
        } else {
            echo '<p style="margin:0 0 8px">' . esc_html( $ask_line ) . '</p>';
            echo '<p style="margin:0 0 20px;color:#5B6472">' . esc_html__( 'You will still get the emails you need about a booking you make, such as a confirmation or a receipt.', 'hvacb' ) . '</p>';
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
            echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
            echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
            echo '<input type="hidden" name="k" value="' . esc_attr( $scope ) . '">';
            echo '<button type="submit" style="background:#0F172A;color:#fff;border:0;border-radius:8px;padding:13px 22px;font-size:16px;font-weight:700;cursor:pointer">';
            echo esc_html( $button ) . '</button></form>';
        }
        echo '<p style="margin:22px 0 0;font-size:14px;color:#5B6472">' . esc_html( $business ) . '</p>';
        echo '</div></div></body></html>';
        exit;
    }

    /**
     * Round trip inside WordPress, using an address that cannot be a customer.
     * It records and then removes its own entry, so nothing is left behind.
     */
    public static function smoke(): array {
        $email  = 'hvacb-optout-smoke@example.invalid';
        $id     = self::id_for( $email );
        $before = self::opted_out( $email );
        $checks = array(
            'id_is_forty_hex'            => self::valid_id( $id ),
            'id_is_stable'               => $id === self::id_for( $email ),
            'id_ignores_case_and_space'  => $id === self::id_for( '  HVACB-Optout-Smoke@Example.invalid ' ),
            'a_different_address_differs' => $id !== self::id_for( 'someone-else@example.invalid' ),
            'no_address_in_the_link'     => false === strpos( self::link( $email ), 'example.invalid' ),
            'link_carries_the_id'        => false !== strpos( self::link( $email ), $id ),
            'empty_address_has_no_id'    => '' === self::id_for( '' ) && '' === self::link( '' ),
            'rubbish_id_is_refused'      => ! self::valid_id( 'nope' ) && ! self::record( 'nope' ),
            'not_opted_out_to_start'     => ! $before,
        );
        $followup = self::id_for( $email, 'followups' );
        $checks['the_two_kinds_differ']       = $id !== $followup && self::valid_id( $followup );
        $checks['an_unknown_kind_is_safe']   = $id === self::id_for( $email, 'nonsense' );
        $checks['the_link_carries_the_kind'] = false !== strpos( self::link( $email, 'followups' ), 'k=followups' );
        $checks['recording_works']           = self::record( $id ) && self::opted_out( $email );
        $checks['recording_repeats_safely']  = self::record( $id ) && self::opted_out( $email );
        // The decisive one: stopping reminders must not stop review requests.
        $checks['one_kind_does_not_stop_the_other'] = ! self::opted_out( $email, 'followups' );
        $checks['forgetting_works']          = self::forget( $id ) && ! self::opted_out( $email );
        $failed = array_keys( array_filter( $checks, static function ( $ok ): bool {
            return ! $ok;
        } ) );
        return array(
            'success'       => array() === $failed,
            'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed,
            'checks'        => $checks,
            'recorded_now'  => count( self::all() ),
        );
    }
}
