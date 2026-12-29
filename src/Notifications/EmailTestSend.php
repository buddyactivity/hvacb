<?php
/**
 * "Send me a test" for the emails the shared design engine assembles.
 *
 * It sends the message the customer would actually receive: the approved design
 * where there is one, with the native parts that must survive it (invoice lines,
 * the points ledger, plan details) preserved exactly as the real senders do. With
 * no approved design it sends the standard wording, and says so.
 *
 * It never loads, creates or changes a booking, and it never looks up a customer:
 * every value is the catalogue's own sample data. The recipient is always the
 * signed-in person's own address, so this cannot be pointed at anyone else.
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

use HVACB\Core\TerminologyRegistry;
use HVACB\Plans\PlanEmail;
use HVACB\Plans\PlanMail;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

final class EmailTestSend {

    /** One test per email per minute, per person. */
    const THROTTLE = 60;

    const LAST = 'hvacb_email_test_send_last_v1';

    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 12 );
    }

    /** The keys this class can assemble, with their design mode. */
    public static function keys(): array {
        $out = array();
        foreach ( EmailCatalogue::entries() as $key => $entry ) {
            if ( ! EmailNativeNonFinancialDesign::supports( $key ) || empty( $entry['available'] ) ) {
                continue;
            }
            $out[ $key ] = array(
                'label'    => (string) $entry['label'],
                'group'    => (string) $entry['group'],
                'enabled'  => ! empty( $entry['enabled'] ),
                'mode'     => self::mode( $key ),
                'designed' => null !== EmailNativeNonFinancialDesign::approved( $key ),
            );
        }
        return $out;
    }

    /**
     * How a design is applied to this email.
     *
     * replace: the design owns the subject and the whole body.
     * intro:   the design sits above, and the native record stays below it.
     * intro_native_subject: as intro, and the native subject is kept.
     */
    public static function mode( string $key ): string {
        if ( EmailBookingFinancialContract::supports( $key ) || 'booking.points_earned' === $key ) {
            return 'intro';
        }
        if ( EmailPlanDesignContract::supports( $key ) || EmailRewardNoticeDesignContract::supports( $key ) ) {
            return 'intro_native_subject';
        }
        return 'replace';
    }

    /** The native message for one key, built from sample facts only. */
    private static function native( string $key ): ?array {
        $parts = explode( '.', $key, 2 );
        $area  = (string) $parts[0];
        $kind  = (string) ( $parts[1] ?? '' );
        $facts = EmailCatalogue::sample_facts();
        $facts['business'] = (string) ( Brand::get()['name'] ?? '' );
        $facts['word']     = strtolower( TerminologyRegistry::singular( 'booking' ) );
        if ( 'booking' === $area ) {
            $facts['custom'] = (string) ( BookingMail::texts()[ $kind ] ?? '' );
            return array( BookingEmail::build( $kind, $facts ), $facts );
        }
        if ( 'account' === $area ) {
            $facts['custom'] = (string) ( AccountMail::texts()[ $kind ] ?? '' );
            return array( AccountEmail::build( $kind, $facts ), $facts );
        }
        if ( 'plan' === $area ) {
            $facts['custom'] = (string) ( PlanMail::texts()[ $kind ] ?? '' );
            // Plan visit emails read 'due' as a date; booking emails read it as an amount.
            if ( isset( $facts['due_date'] ) ) {
                $facts['due'] = $facts['due_date'];
            }
            return array( PlanEmail::build( $kind, $facts ), $facts );
        }
        if ( 'loyalty' === $area ) {
            $sample = EmailRewardNoticeDesignContract::sample_facts( $key );
            $facts  = $facts + (array) $sample;
            if ( 'scratch_card' === $kind ) {
                $card = array( 'name' => (string) ( $sample['card'] ?? '' ), 'expires' => (string) ( $sample['expires'] ?? '' ) );
                return array( RewardCardEmail::build( $card, $facts ), $facts );
            }
            return array( ExpiryEmail::build( 'points_expiring' === $kind ? 'points' : 'vouchers', $facts ), $facts );
        }
        return null;
    }

    /**
     * Assemble exactly what a customer would receive.
     *
     * @return array|null null when the key is not testable here.
     */
    public static function build( string $key ): ?array {
        if ( ! EmailNativeNonFinancialDesign::supports( $key ) ) {
            return null;
        }
        $built = self::native( $key );
        if ( ! is_array( $built ) || ! is_array( $built[0] ) ) {
            return null;
        }
        list( $native, $facts ) = $built;
        if ( empty( $native['subject'] ) || empty( $native['html'] ) ) {
            return null;
        }
        // The builders return the message body; the real senders wrap it in the shared layout, so the test does too.
        $native['html'] = TransactionalLayout::wrap( \HVACB\Marketing\CampaignBuilder::brand(), (string) $native['subject'], (string) $native['html'] );
        $mail   = array( 'subject' => (string) $native['subject'], 'html' => (string) $native['html'] );
        $mode   = self::mode( $key );
        $used   = false;
        $status = 'standard';
        try {
            $snapshot = EmailNativeNonFinancialDesign::approved( $key );
            $rendered = null;
            if ( is_array( $snapshot ) ) {
                $status   = 'design_would_not_render';
                $rendered = EmailNativeNonFinancialDesign::render( $key, $snapshot, self::design_facts( $key, $facts ) );
            }
            if ( is_array( $rendered ) ) {
                // The design filled in. Anything that fails from here is the merge
                // that re-attaches the official native record, not the design.
                $status = 'native_record_not_merged';
                // The same merges the real senders apply, in the same order.
                if ( EmailBookingFinancialContract::supports( $key ) ) {
                    $rendered = EmailBookingFinancialContract::preserve_native_financial_record( $mail, $rendered, $key );
                } elseif ( 'booking.points_earned' === $key ) {
                    $rendered = EmailLoyaltyDesignContract::preserve_native( $key, $mail, $rendered );
                } elseif ( EmailPlanDesignContract::supports( $key ) ) {
                    $rendered = EmailPlanDesignContract::preserve_native( $key, $mail, $rendered );
                } elseif ( EmailRewardNoticeDesignContract::supports( $key ) ) {
                    $rendered = EmailRewardNoticeDesignContract::preserve_native( $key, $mail, $rendered );
                }
                if ( is_array( $rendered ) && is_string( $rendered['html'] ?? null ) && '' !== trim( (string) $rendered['html'] ) ) {
                    // The same tidy the real senders get: one footer, the native record in its own card.
                    $mail['html'] = EmailRecordMerge::tidy( (string) $rendered['html'] );
                    // Plan and loyalty keep their native, verified subject.
                    if ( 'intro_native_subject' !== $mode && ! empty( $rendered['subject'] ) ) {
                        $mail['subject'] = (string) $rendered['subject'];
                    }
                    $used   = true;
                    $status = 'design';
                }
            }
        } catch ( \Throwable $e ) {
            // A design problem must never stop a test of the standard email.
            $mail   = array( 'subject' => (string) $native['subject'], 'html' => (string) $native['html'] );
            $used   = false;
            $status = 'design_would_not_render';
        }
        return array(
            'key'         => $key,
            'subject'     => $mail['subject'],
            'html'        => $mail['html'],
            'used_design' => $used,
            'status'      => $status,
            'mode'        => $mode,
        );
    }

    /**
     * The facts the DESIGN is rendered with.
     *
     * The design engine reads its values through EmailAuthoringContext, whose
     * field names differ from the ones the native builders read, so it must be
     * given that context's own sample facts. Passing the catalogue's facts here
     * leaves required fields empty, and render() then returns null and the test
     * quietly shows the standard wording instead of the design.
     *
     * @param string $key    Catalogue key.
     * @param array  $native The facts the native message was built from.
     */
    private static function design_facts( string $key, array $native ): array {
        $facts = EmailAuthoringContext::sample_facts();
        if ( EmailPlanDesignContract::supports( $key ) ) {
            // A plan name is only ever verified in PlanMail's own facts.
            $plan = trim( (string) ( $native['plan'] ?? '' ) );
            if ( '' !== $plan ) {
                $facts['plan'] = $plan;
            }
        }
        if ( EmailRewardNoticeDesignContract::supports( $key ) ) {
            $facts = $facts + (array) EmailRewardNoticeDesignContract::sample_facts( $key );
        }
        return $facts;
    }

    /** Send one test to the signed-in person's own address. */
    public static function send( string $key ): array {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            return array( 'success' => false, 'error' => 'permission_required' );
        }
        $entry = EmailCatalogue::get( $key );
        if ( ! is_array( $entry ) || ! EmailNativeNonFinancialDesign::supports( $key ) ) {
            return array( 'success' => false, 'error' => 'email_cannot_be_tested_here', 'testable' => array_keys( self::keys() ) );
        }
        if ( empty( $entry['available'] ) ) {
            return array( 'success' => false, 'error' => 'feature_switched_off_for_this_business', 'feature' => (string) $entry['feature'] );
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
        $built = self::build( $key );
        if ( ! is_array( $built ) ) {
            return array( 'success' => false, 'error' => 'this_email_could_not_be_assembled' );
        }
        set_transient( $throttle, 1, self::THROTTLE );

        $notice = '<p style="background:#FFFBEB;border:1px solid #FDE68A;color:#78350F;'
            . 'padding:12px 16px;margin:0;font-family:Arial,Helvetica,sans-serif;font-size:14px;text-align:center">'
            . esc_html__( 'Test email. The details below are sample data, not a real customer or appointment.', 'hvacb' )
            . '</p>';
        $body    = (string) $built['html'];
        $body    = preg_match( '/<body\b[^>]*>/i', $body )
            ? (string) preg_replace( '/<body\b[^>]*>/i', '$0' . $notice, $body, 1 )
            : $notice . $body;
        $subject = '[Test] ' . (string) $built['subject'];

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
                $subject,
                $body,
                array( 'Content-Type: text/html; charset=UTF-8', 'X-HVACB-Test-Send: 1' )
            );
        } catch ( \Throwable $e ) {
            $failure_code = 'wp_mail_threw_exception';
        } finally {
            remove_action( 'wp_mail_failed', $watch, 10 );
        }

        $result = array(
            'success'     => $accepted,
            'key'         => $key,
            'label'       => (string) $entry['label'],
            'sent_to'     => $recipient,
            'subject'     => $subject,
            'used_design' => (bool) $built['used_design'],
            'status'      => (string) $built['status'],
            'mode'        => (string) $built['mode'],
            'sample_only' => true,
            'error'       => $failure_code,
            'note'        => self::note( (string) $built['status'] ),
        );
        update_option( self::LAST, array(
            'key'      => $key,
            'at'       => current_time( 'mysql', true ),
            'accepted' => $accepted,
            'by'       => (int) $user->ID,
            'error'    => $failure_code,
        ), false );
        return $result;
    }

    private static function note( string $status ): string {
        if ( 'design' === $status ) {
            return 'This is your approved design, assembled the way the real email is.';
        }
        if ( 'design_would_not_render' === $status ) {
            return 'A design is approved, but it could not be filled in with sample data, so this test shows '
                . 'the standard wording. One of the fields the design uses has no sample value. Whether a real '
                . 'email would use the design depends on that field being filled for a real customer, so check it.';
        }
        if ( 'native_record_not_merged' === $status ) {
            return 'The design filled in, but the official record that must sit underneath it (the payment or '
                . 'invoice lines, the points ledger, or the plan details) could not be attached to sample data, '
                . 'so this test shows the standard wording instead. A real email carries that record, so this '
                . 'is a limit of the test rather than of the email.';
        }
        return 'No design is approved for this email, so this is the standard wording.';
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }
        wp_register_ability( 'hvacb-email-design/send-test-email', array(
            'label'       => 'Send yourself a test of one email',
            'description' => 'Sends one email to your own account address, assembled exactly as a customer would receive it, '
                . 'using sample data. Never touches a booking or a customer. Without a key it lists what can be tested.',
            'category'    => 'hvacb-email-design',
            'permission_callback' => static function (): bool {
                return current_user_can( 'hvacb_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                $key = isset( $input['key'] ) ? sanitize_text_field( (string) $input['key'] ) : '';
                if ( '' === $key ) {
                    return array( 'success' => false, 'testable' => self::keys() );
                }
                return self::send( $key );
            },
            'input_schema' => array(
                'type'       => 'object',
                'properties' => array(
                    'key' => array(
                        'type'        => 'string',
                        'description' => 'Catalogue key, for example booking.completed. Omit to list what can be tested.',
                        'maxLength'   => 64,
                    ),
                ),
                'additionalProperties' => false,
            ),
            'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai'     => array(
                    'tab_group'       => 'other',
                    'sub_group'       => 'hvacb-email-design',
                    'sub_group_label' => 'HVACB Email Design',
                ),
                'mcp'         => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
            ),
        ) );
    }
}
