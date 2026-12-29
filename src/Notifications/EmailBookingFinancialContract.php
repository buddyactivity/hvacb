<?php
/**
 * Group 3: source-reviewed financial email safety contract (no sends).
 *
 * Financial amounts, invoice itemization, tax and links remain native
 * BookingMail/BookingEmail facts. MailerPress may supply only a validated
 * visual introduction, never a replacement for the authoritative record.
 * The native event/InvoiceRules/notice-log owns whether and when to send.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailBookingFinancialContract {
    public const KINDS = array(
        'booking.invoice'          => 'invoice',
        'booking.payment_received' => 'payment_received',
        'booking.payment_due'      => 'payment_due',
        'booking.payment_failed'   => 'payment_failed',
        'booking.refunded'         => 'refunded',
    );

    public static function supports( string $key ): bool {
        return array_key_exists( $key, self::KINDS );
    }

    /**
     * Six preverified event-neutral fields. No fabricated amount, invoice no.,
     * gateway status, tax, refund URL or payment link may be AI authored.
     */
    public static function fields( string $key ): array {
        return self::supports( $key ) ? EmailFieldMeanings::fields( $key ) : array();
    }

    public static function purpose( string $key ): string {
        switch ( $key ) {
            case 'booking.invoice':
                return 'A verified recipient is being sent a real positive-value booking invoice. The native invoice line items, taxes, balances, document number and link are preserved verbatim.';
            case 'booking.payment_received':
                return 'A recorded hvacb_order_settled event, not a new booking. Native content remains authoritative for the cumulative paid value.';
            case 'booking.payment_due':
                return 'An actual positive unpaid balance is owed on an eligible upcoming/finished service, without unresolved payment-evidence review. Native current amount due is authoritative.';
            case 'booking.payment_failed':
                return 'An actual hvacb_payment_failed callback for a still-unpaid or partially paid order. Do not assume the entire booking failed or a new payment link exists.';
            case 'booking.refunded':
                return 'An actual hvacb_order_refunded event with a positive refund and reflected refund state. Native refund amount and timing are authoritative.';
        }
        return 'Unsupported financial event.';
    }

    public static function authoring_rules( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        $standard = array(
            'Financial emails are transactional, never marketing. BookingMail alone decides eligibility, recipient, claim, retry and wp_mail.',
            'Only six safe text fields may be authored: customer.name, booking.reference, booking.services, business.name, business.phone and terminology.booking.',
            'Do not add amounts, invoice numbers, line items, tax, gateway IDs, payment URLs, refunds or balances by AI token or fixed example: the native BookingEmail record supplies all financial particulars.',
            'The approved MailerPress design is a visual introduction ONLY; the entire original native financial message is appended intact in the same HTML body. Never remove its itemized invoice, tax, amount due or original invoice link.',
            'An invalid or missing client-local snapshot falls back to native email unchanged; updates never overwrite saved client editor links or immutable snapshots.',
            'Do not change InvoiceRules verified-address HOLD/SEND/SKIP or owner on/off switches, financial-event callbacks, payment-evidence review or the notice log.',
        );
        if ( $key === 'booking.invoice' ) { return array_merge( array(
            'Introduce the official invoice without inventing totals or invoice number; preserve the full real invoice table, tax, paid/due rows and authorized download link.',
            'Do not send or claim an invoice to an unverified address: the existing InvoiceRules hold is authoritative.',
        ), $standard );
        }
        if ( $key === 'booking.payment_received' ) { return array_merge( array(
            'Say a payment was received; do not claim the full balance was paid because a settled event can be a partial payment.',
            'The native paid value reflects recorded cumulative paid amount, not necessarily the incremental transaction.',
        ), $standard );
        }
        if ( $key === 'booking.payment_due' ) { return array_merge( array(
            'Say a positive balance remains; do not invent a due date, late fee, payment link or guarantee that an earlier payment has not yet been recorded.',
            'The original native due amount is max(total_minor - paid_minor,0) and must not be replaced by template text.',
        ), $standard );
        }
        if ( $key === 'booking.payment_failed' ) { return array_merge( array(
            'Say a payment attempt was unsuccessful; do not assert that all other payments failed or that a customer was charged again.',
            'Do not create any payment URL: only an owner-approved provider transaction could supply one in a later, separately reviewed phase.',
        ), $standard );
        }
        return array_merge( array(
            'Say that a refund was issued according to the native event; do not infer that the entire order or all prior payments were refunded.',
            'Retain the authoritative native refund amount and do not promise a bank arrival date.',
        ), $standard );
    }

    /** Source-only semantics; specific money amounts are never allowed in the AI-authored visual shell. */
    public static function content_issues( string $key, string $subject, string $html ): array {
        if ( ! self::supports( $key ) ) { return array( 'Unreviewed financial event.' );
        }
        $text = trim( wp_strip_all_tags( $subject . ' ' . $html ) );
        $issues = array();
        if ( preg_match( '/(?:₹|\$|€|£)\s*[0-9]|\b[0-9][0-9.,]*\s*(?:rupees|dollars|usd|inr)\b/i', $text ) ) {
            $issues[] = 'Financial amounts in visual copy are not verified against the order.';
        }
        if ( preg_match( '/\b(?:guaranteed\s+refund|instant\s+refund|refunded\s+in\s+[0-9]+\s+days?|payment\s+link|pay\s+at\s+https?:\/\/|transaction\s+id\s*[:#])/i', $text ) ) {
            $issues[] = 'Do not invent bank settlement timing, provider links or transaction IDs.';
        }
        if ( preg_match( '/\b(?:tomorrow|yesterday|today|next\s+week)\b/i', $text ) ) {
            $issues[] = 'Financial events have no verified relative dates.';
        }
        if ( $key === 'booking.invoice' ) {
            if ( ! preg_match( '/\binvoice\b/i', $text ) ) {
                $issues[] = 'Invoice introduction must clearly identify the official invoice.';
            }
            if ( preg_match( '/\b(?:invoice\s+(?:paid|settled)|fully\s+paid|refund\s+(?:issued|sent)|payment\s+failed)\b/i', $text ) ) {
                $issues[] = 'An invoice must not claim a payment or refund status.';
            }
        } elseif ( $key === 'booking.payment_received' ) {
            if ( ! preg_match( '/\bpayment\s+(?:received|recorded|processed)\b/i', $text ) ) {
                $issues[] = 'Payment receipt introduction must identify a received payment.';
            }
            if ( preg_match( '/\b(?:fully\s+paid|paid\s+in\s+full|balance\s+(?:is|now)\s+zero|refund(?:ed)?|failed\s+payment)\b/i', $text ) ) {
                $issues[] = 'A partial payment must not be described as full settlement or refund.';
            }
        } elseif ( $key === 'booking.payment_due' ) {
            if ( ! preg_match( '/\b(?:balance\s+due|payment\s+due|outstanding\s+balance)\b/i', $text ) ) {
                $issues[] = 'The message must describe a real outstanding balance.';
            }
            if ( preg_match( '/\b(?:fully\s+paid|payment\s+received|refund(?:ed)?|late\s+fee|penalty)\b/i', $text ) ) {
                $issues[] = 'An outstanding balance message must not claim settlement or a penalty.';
            }
        } elseif ( $key === 'booking.payment_failed' ) {
            if ( ! preg_match( '/\b(?:payment\s+(?:attempt\s+)?failed|payment\s+did\s+not\s+go\s+through|could\s+not\s+process\s+(?:the|your)\s+payment)\b/i', $text ) ) {
                $issues[] = 'Say clearly that a payment attempt failed.';
            }
            if ( preg_match( '/\b(?:payment\s+received|fully\s+paid|charged\s+again|refund(?:ed)?)\b/i', $text ) ) {
                $issues[] = 'A failed payment must not imply receipt, new charge or refund.';
            }
        } elseif ( $key === 'booking.refunded' ) {
            if ( ! preg_match( '/\b(?:refund\s+(?:(?:was|has\s+been)\s+)?(?:issued|processed|recorded)|amount\s+refunded|refunded)\b/i', $text ) ) {
                $issues[] = 'Say clearly that an actual refund was recorded.';
            }
            if ( preg_match( '/\b(?:full\s+refund|fully\s+refunded|all\s+payments\s+refunded|payment\s+failed|payment\s+due)\b/i', $text ) ) {
                $issues[] = 'Do not promise a full refund unless the authoritative native event says so.';
            }
        }
        return array_values( array_unique( $issues ) );
    }

    /**
     * Defensive subset of authoritative native send predicates.
     * Deliberately strict: an unknown or unsynced event uses the original native
     * email, not the MailerPress visual shell.
     */
    public static function eligible( string $key, array $booking, array $vars = array(), ?int $now = null ): bool {
        if ( ! self::supports( $key )
            || (string) ( $booking['status'] ?? '' ) !== 'success'
            || ! empty( $booking['is_enquiry'] ) || ! empty( $booking['is_test'] ) ) {
            return false;
        }
        $total = (int) ( $booking['total_minor'] ?? 0 );
        $paid = (int) ( $booking['paid_minor'] ?? 0 );
        $paymentState = (string) ( $booking['payment_state'] ?? '' );
        if ( $key === 'booking.invoice' ) {
            return $total > 0 && ! empty( $booking['email_verified'] )
                && InvoiceRules::decide( $booking, true, true ) === InvoiceRules::SEND;
        }
        if ( $key === 'booking.payment_received' ) {
            return $paid > 0 && in_array( $paymentState, array( 'partial', 'paid' ), true );
        }
        if ( $key === 'booking.payment_due' ) {
            return BookingEmail::amount_due( $booking ) > 0
                && BookingEmail::payment_due( $booking, $now ?? time() )
                && trim( (string) ( $vars['due'] ?? '' ) ) !== '';
        }
        if ( $key === 'booking.payment_failed' ) {
            return in_array( $paymentState, array( 'unpaid', 'partial' ), true );
        }
        return in_array( $paymentState, array( 'refunded', 'part_refunded' ), true )
            && $paid >= 0 && trim( (string) ( $vars['refunded'] ?? '' ) ) !== '';
    }

    /**
     * Preserve all of the original wrapped native finance HTML, including the
     * authoritative invoice table/tax/links. The approved draft is only a
     * visual introduction; it never becomes an alternate invoice ledger.
     */
    public static function preserve_native_financial_record( array $original, array $rendered, string $key ): ?array {
        if ( ! self::supports( $key )
            || ! isset( $original['html'], $rendered['html'], $rendered['subject'] )
            || ! is_string( $original['html'] ) || ! is_string( $rendered['html'] ) ) {
            return null;
        }
        if ( ! preg_match( '/<body\b[^>]*>([\s\S]*?)<\/body>/i', $original['html'], $match )
            || ! preg_match( '/<\/body>/i', $rendered['html'] ) ) {
            return null;
        }
        $native = trim( (string) $match[1] );
        if ( $native === '' ) { return null;
        }
        if ( $key === 'booking.invoice' ) {
            // Never replace itemization or official invoice row/link if present.
            if ( stripos( $native, '<table' ) === false
                || stripos( $native, 'Amount' ) === false
                || stripos( $native, 'Total' ) === false ) {
                return null;
            }
        }
        $block = '<div role="presentation" data-hvacb-native-financial="1" '
            . 'style="max-width:720px;margin:20px auto;padding:16px;border-top:1px solid #ddd">'
            . $native . '</div>';
        $combined = preg_replace_callback( '/<\/body>/i',
            static function () use ( $block ): string { return $block . '</body>'; },
            $rendered['html'], 1 );
        if ( ! is_string( $combined ) || strlen( $combined ) > 1048576 ) { return null;
        }
        return array(
            // An official invoice subject can include a real FluentCart invoice no.
            // Do not replace it with a visual editor's generic reference.
            'subject' => $key === 'booking.invoice'
                ? (string) ( $original['subject'] ?? $rendered['subject'] )
                : (string) $rendered['subject'],
            'html' => $combined,
        );
    }

    /** Synthetic, deterministic tests: no DB, order, customer, cron or SMTP operation. */
    public static function smoke(): array {
        $base = array(
            'status' => 'success', 'is_enquiry' => 0, 'is_test' => 0,
            'customer_email' => 'sample@example.com', 'email_verified' => 1,
            'total_minor' => 10000, 'paid_minor' => 2000,
            'payment_state' => 'partial', 'payment_evidence_status' => 'none',
            'confirmation_status' => 'confirmed', 'fulfilment_status' => 'completed',
            'starts_at_utc' => '2036-01-01 12:00:00',
        );
        $invoice = $base;
        $paid = array_merge( $base, array( 'paid_minor' => 10000, 'payment_state' => 'paid' ) );
        $refund = array_merge( $paid, array( 'payment_state' => 'part_refunded' ) );
        $failed = array_merge( $base, array( 'paid_minor' => 0, 'payment_state' => 'unpaid' ) );
        $draft = static function ( string $key, string $copy ): array {
            return self::content_issues( $key,
                'Update for [[HVACB:booking.reference]]',
                '<body>Hello [[HVACB:customer.name]] at [[HVACB:business.name]]. ' . $copy . '</body>' );
        };
        $native = array( 'subject' => 'Your official invoice #AB123',
            'html' => '<html><body><table><tr><th>Item</th><th>Amount</th></tr>'
                . '<tr><td>Service</td><td>₹100</td></tr>'
                . '<tr><td>Total</td><td>₹100</td></tr></table>'
                . '<a href="https://example.com/invoice">Invoice</a></body></html>' );
        $shell = array( 'subject' => 'Invoice reference', 'html' => '<html><body>Custom visual intro</body></html>' );
        $merged = self::preserve_native_financial_record( $native, $shell, 'booking.invoice' );
        $checks = array(
            'five_reviewed_financial_events' => count( self::KINDS ) === 5,
            'security_key_not_supported' => ! self::supports( 'identity.verification' ),
            'six_verified_nonmoney_text_fields' =>
                count( self::fields( 'booking.invoice' ) ) === 6
                && count( self::fields( 'booking.refunded' ) ) === 6,
            'no_made_up_money_fields' => ! isset( self::fields( 'booking.payment_due' )['payment.amount'] ),
            'verified_positive_invoice_allowed' => self::eligible( 'booking.invoice', $invoice ),
            'unverified_invoice_rejected' => ! self::eligible( 'booking.invoice',
                array_merge( $invoice, array( 'email_verified' => 0 ) ) ),
            'zero_value_invoice_rejected' => ! self::eligible( 'booking.invoice',
                array_merge( $invoice, array( 'total_minor' => 0 ) ) ),
            'enquiry_invoice_rejected' => ! self::eligible( 'booking.invoice',
                array_merge( $invoice, array( 'is_enquiry' => 1 ) ) ),
            'recorded_paid_status_supported' => self::eligible( 'booking.payment_received', $paid ),
            'partial_receipt_supported' => self::eligible( 'booking.payment_received', $base ),
            'unpaid_receipt_not_represented_as_received' => ! self::eligible( 'booking.payment_received', $failed ),
            'positive_due_on_completed_booking' => self::eligible( 'booking.payment_due', $base,
                array( 'due' => '₹80.00' ) ),
            'paid_booking_has_no_balance_due' => ! self::eligible( 'booking.payment_due', $paid,
                array( 'due' => '₹0.00' ) ),
            'reported_payment_is_not_chased' => ! self::eligible( 'booking.payment_due',
                array_merge( $base, array( 'payment_evidence_status' => 'reported' ) ),
                array( 'due' => '₹80.00' ) ),
            'failure_event_only_on_unpaid_or_partial' => self::eligible( 'booking.payment_failed', $failed ),
            'settled_booking_not_sent_failed_visual' => ! self::eligible( 'booking.payment_failed', $paid ),
            'recorded_refund_with_amount' => self::eligible( 'booking.refunded', $refund,
                array( 'refunded' => '₹20.00' ) ),
            'no_refund_state_blocks_refund_visual' => ! self::eligible( 'booking.refunded', $paid,
                array( 'refunded' => '₹20.00' ) ),
            'missing_refund_event_amount_blocks_visual' => ! self::eligible( 'booking.refunded', $refund ),
            'test_booking_excluded_everywhere' => ! self::eligible( 'booking.payment_due',
                array_merge( $base, array( 'is_test' => 1 ) ), array( 'due' => '₹80.00' ) ),
            'valid_invoice_copy' => ! $draft( 'booking.invoice', 'Your invoice is available.' ),
            'invoice_cannot_claim_settled' => !! $draft( 'booking.invoice', 'Your invoice is fully paid.' ),
            'valid_payment_received_copy' => ! $draft( 'booking.payment_received', 'Payment received. Thank you.' ),
            'received_not_automatically_fully_paid' => !! $draft( 'booking.payment_received', 'Payment received and paid in full.' ),
            'valid_due_copy' => ! $draft( 'booking.payment_due', 'There is a balance due.' ),
            'penalty_claim_forbidden' => !! $draft( 'booking.payment_due', 'There is a balance due plus a penalty.' ),
            'valid_failed_copy' => ! $draft( 'booking.payment_failed', 'Your payment attempt failed.' ),
            'failed_cannot_claim_refund' => !! $draft( 'booking.payment_failed', 'Payment failed, your refund is sent.' ),
            'valid_refund_copy' => ! $draft( 'booking.refunded', 'Your refund was issued.' ),
            'refund_cannot_imply_full' => !! $draft( 'booking.refunded', 'Your full refund was issued.' ),
            'visual_money_literal_rejected' => !! $draft( 'booking.invoice', 'Invoice total ₹100.00.' ),
            'native_invoice_totals_preserved' => is_array( $merged ) &&
                str_contains( $merged['html'], '<td>Total</td><td>₹100</td>' ),
            'native_invoice_link_preserved' => is_array( $merged ) &&
                str_contains( $merged['html'], 'https://example.com/invoice' ),
            'native_invoice_subject_preserved' => is_array( $merged ) &&
                $merged['subject'] === 'Your official invoice #AB123',
            'no_full_body_replacement' => is_array( $merged ) &&
                str_contains( $merged['html'], 'Custom visual intro' )
                && str_contains( $merged['html'], 'data-hvacb-native-financial="1"' ),
            'missing_official_invoice_table_falls_back' =>
                null === self::preserve_native_financial_record(
                    array( 'html' => '<html><body>Not an invoice</body></html>' ),
                    $shell, 'booking.invoice' ),
        );
        $failedChecks = array_keys( array_filter( $checks, static fn( $ok ) => ! $ok ) );
        return array(
            'success' => ! $failedChecks, 'passed_checks' => count( $checks ) - count( $failedChecks ),
            'failed_checks' => $failedChecks, 'checks' => $checks,
            'no_data_changed' => true, 'no_email_sent' => true, 'no_customer_records_read' => true,
        );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-financial-contract-smoke', array(
            'label' => 'Read-only five-event financial safety, native record preservation and eligibility smoke',
            'description' => 'Synthetic invoice/receipt/due/failed/refund safety checks. No real orders, customer records, cron, or email.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::smoke();
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ), 'passed_checks' => array( 'type' => 'integer' ) ),
                'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }
}
