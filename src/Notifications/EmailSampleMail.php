<?php
/**
 * The sample version of any customer email, and "Send me a test" for the ones the shared
 * design engine does not assemble (enquiry received, request received, confirmed).
 *
 * compose() is the single place that builds a sample email from fictional details, so the
 * on-screen preview and the test email can never disagree. send() mails that sample to the
 * signed-in person's own address and never to anyone else. It never reads or changes a
 * booking or a customer.
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailSampleMail {

    /** One test per email per minute, per person. */
    const THROTTLE = 60;

    /**
     * Build one sample email from fictional details.
     *
     * @return array|null array( 'subject' => string, 'html' => string ), or null when no sample exists.
     */
    public static function compose( string $key ): ?array {
        $facts = EmailCatalogue::sample_facts();
        if ( EmailDesignBinding::KEY === $key ) {
            $mail = EmailDesignBinding::preview_approved();
            return $mail ? $mail : self::native_wrapped( 'confirmed', $facts );
        }
        if ( EmailRequestDesign::KEY === $key ) {
            $mail = EmailRequestDesign::preview_approved();
            return $mail ? $mail : self::native_wrapped( 'request_received', $facts );
        }
        $mail = EmailCatalogue::compose( $key, $facts );
        return is_array( $mail ) ? $mail : null;
    }

    /** The standard wording for one booking email, in the same wrapper a real booking gets. */
    private static function native_wrapped( string $kind, array $facts ): ?array {
        $native = BookingEmail::build( $kind, array_merge( $facts, array(
            'word'   => strtolower( \HVACB\Core\TerminologyRegistry::singular( 'booking' ) ),
            'custom' => (string) ( BookingMail::texts()[ $kind ] ?? '' ),
        ) ) );
        if ( ! $native ) {
            return null;
        }
        return array(
            'subject' => $native['subject'],
            'html'    => TransactionalLayout::wrap( \HVACB\Marketing\CampaignBuilder::brand(), $native['subject'], $native['html'] ),
        );
    }

    /** Send the sample to the signed-in person's own address. */
    public static function send( string $key ): array {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            return array( 'success' => false, 'error' => 'permission_required' );
        }
        $entry = EmailCatalogue::get( $key );
        if ( ! is_array( $entry ) ) {
            return array( 'success' => false, 'error' => 'unknown_email' );
        }
        if ( empty( $entry['available'] ) ) {
            return array( 'success' => false, 'error' => 'feature_switched_off_for_this_business' );
        }
        $user      = wp_get_current_user();
        $recipient = strtolower( sanitize_email( (string) ( $user->user_email ?? '' ) ) );
        if ( ! is_email( $recipient ) ) {
            return array( 'success' => false, 'error' => 'your_account_has_no_valid_email' );
        }
        $throttle = 'hvacb_test_send_' . substr( hash( 'sha256', $key . '|' . (int) $user->ID ), 0, 32 );
        if ( get_transient( $throttle ) ) {
            return array( 'success' => false, 'error' => 'please_wait_a_minute_before_testing_this_email_again' );
        }
        $mail = self::compose( $key );
        if ( ! is_array( $mail ) || empty( $mail['subject'] ) || empty( $mail['html'] ) ) {
            return array( 'success' => false, 'error' => 'this_email_could_not_be_assembled' );
        }
        set_transient( $throttle, 1, self::THROTTLE );

        $notice = '<p style="background:#FFFBEB;border:1px solid #FDE68A;color:#78350F;'
            . 'padding:12px 16px;margin:0;font-family:Arial,Helvetica,sans-serif;font-size:14px;text-align:center">'
            . esc_html__( 'Test email. The details below are sample data, not a real customer or appointment.', 'hvacb' )
            . '</p>';
        $body = (string) $mail['html'];
        $body = preg_match( '/<body\b[^>]*>/i', $body )
            ? (string) preg_replace( '/<body\b[^>]*>/i', '$0' . $notice, $body, 1 )
            : $notice . $body;

        $failure_code = '';
        $watch        = static function ( $error ) use ( &$failure_code ): void {
            if ( is_wp_error( $error ) ) {
                $failure_code = (string) $error->get_error_code();
            }
        };
        add_action( 'wp_mail_failed', $watch, 10, 1 );
        $accepted = false;
        try {
            $accepted = (bool) wp_mail(
                $recipient,
                '[Test] ' . (string) $mail['subject'],
                $body,
                array( 'Content-Type: text/html; charset=UTF-8', 'X-HVACB-Test-Send: 1' )
            );
        } catch ( \Throwable $e ) {
            $failure_code = 'wp_mail_threw_exception';
        } finally {
            remove_action( 'wp_mail_failed', $watch, 10 );
        }
        return array( 'success' => $accepted, 'key' => $key, 'sent_to' => $recipient, 'sample_only' => true, 'error' => $failure_code );
    }
}
