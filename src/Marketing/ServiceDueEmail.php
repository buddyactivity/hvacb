<?php
/**
 * The "your next service is due" email.
 *
 * This builds only the body. The branded shell — coloured header with the logo,
 * white body, grey contact footer — comes from TransactionalLayout, which is the
 * same shell every other transactional email uses. It also resolves the brand
 * colour and the readable text colour, so there is no second copy of either here.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Notifications\TransactionalLayout;

defined( 'ABSPATH' ) || exit;

final class ServiceDueEmail {

    /** Just the first word of a name, for a warmer greeting than the full name. */
    public static function first_name( string $name ): string {
        $name = trim( preg_replace( '/\s+/', ' ', $name ) ?? '' );
        if ( '' === $name ) {
            return '';
        }
        $parts = explode( ' ', $name );
        return $parts[0];
    }

    /** One fact row for the small summary table. */
    private static function row( string $label, string $value, bool $strong = false ): string {
        return '<tr>'
            . '<td style="padding:8px 0;border-top:1px solid #eef0f3;font-size:14px;color:#6b7280;width:38%">'
            . esc_html( $label ) . '</td>'
            . '<td style="padding:8px 0;border-top:1px solid #eef0f3;font-size:14px;color:#1a2230'
            . ( $strong ? ';font-weight:700' : '' ) . '">' . esc_html( $value ) . '</td>'
            . '</tr>';
    }

    /** The call to action, coloured by the brand and readable on it. */
    private static function cta( string $url, string $label, string $colour ): string {
        $on = EmailBrand::on_color( $colour );
        return '<p style="margin:22px 0 0"><a href="' . esc_url( $url ) . '"'
            . ' style="display:inline-block;background:' . esc_attr( $colour ) . ';color:' . esc_attr( $on ) . ';'
            . 'font-weight:700;font-size:16px;line-height:1.3;text-decoration:none;padding:15px 30px;border-radius:12px">'
            . esc_html( $label ) . '</a></p>';
    }

    /**
     * @param array<string,mixed> $booking One booking row.
     * @param array<string,mixed> $row     The decision from ServiceDueRules.
     * @param array<string,mixed> $brand   From CampaignBuilder::brand(): name, logo, phone, address, color.
     * @return array{subject:string,html:string}
     */
    public static function build( array $booking, array $row, array $brand ): array {
        $colour = EmailBrand::hex( (string) ( $brand['color'] ?? '' ) ) ?: EmailBrand::FALLBACK;

        // The reminder row (ServiceReturn::rows) carries name, due and base; older callers use the other keys.
        $service  = (string) ( $booking['service_name'] ?? '' );
        $service  = '' !== $service ? $service : (string) ( $row['name'] ?? '' );
        $service  = '' !== $service ? $service : __( 'service', 'hvacb' );
        if ( ! empty( $row['unit'] ) ) {
            $service .= ' (' . $row['unit'] . ')';
        }
        $first    = self::first_name( (string) ( $booking['customer_name'] ?? '' ) );
        $due      = (string) ( $row['due_on'] ?? $row['due'] ?? '' );
        $last     = (string) ( $row['last_on'] ?? $row['base'] ?? '' );
        $due_out  = '' !== $due ? date_i18n( 'j M Y', strtotime( $due . ' 12:00:00' ) ) : '';
        $last_out = '' !== $last ? date_i18n( 'j M Y', strtotime( $last . ' 12:00:00' ) ) : '';
        $book_url = (string) ( $brand['book_url'] ?? home_url( '/' ) );

        $subject = '' !== $due_out
            /* translators: 1: service name, 2: date. */
            ? sprintf( __( 'Your %1$s is due on %2$s', 'hvacb' ), $service, date_i18n( 'j M', strtotime( $due . ' 12:00:00' ) ) )
            /* translators: %s: service name. */
            : sprintf( __( 'Your %s is due', 'hvacb' ), $service );

        $hello = '' !== $first
            /* translators: %s: first name. */
            ? sprintf( __( 'Hello %s,', 'hvacb' ), $first )
            : __( 'Hello,', 'hvacb' );

        $line = '' !== $due_out
            /* translators: 1: service name, 2: date. */
            ? sprintf( __( 'Your %1$s is due on %2$s. Book a time that suits you and we will take care of the rest.', 'hvacb' ), $service, $due_out )
            /* translators: %s: service name. */
            : sprintf( __( 'Your %s is due. Book a time that suits you and we will take care of the rest.', 'hvacb' ), $service );

        $rows = self::row( __( 'Service', 'hvacb' ), $service, true );
        if ( '' !== $due_out ) {
            $rows .= self::row( __( 'Due', 'hvacb' ), $due_out, true );
        }
        if ( '' !== $last_out ) {
            $rows .= self::row( __( 'Last done', 'hvacb' ), $last_out );
        }

        $also = (array) ( $row['also'] ?? array() );
        foreach ( $also as $more ) {
            $name = (string) ( $more['name'] ?? '' ) . ( ! empty( $more['unit'] ) ? ' (' . $more['unit'] . ')' : '' );
            $on   = (string) ( $more['due'] ?? '' );
            $rows .= self::row( __( 'Also due', 'hvacb' ), $name . ( '' !== $on ? ', ' . date_i18n( 'j M Y', strtotime( $on . ' 12:00:00' ) ) : '' ), true );
        }
        if ( $also ) {
            /* translators: %d: number of services. */
            $subject = sprintf( __( '%d of your services are due', 'hvacb' ), count( $also ) + 1 );
            $line    = __( 'These are due around the same time. Book a time that suits you and we will take care of the rest.', 'hvacb' );
        }

        $optout = ServiceReminderOptOut::link( (string) ( $booking['customer_email'] ?? '' ), 'reminders' );
        $stop   = '' !== $optout
            ? '<p style="margin:14px 0 0;font-size:14px;color:#6b7280">'
                . esc_html__( 'Would you rather not be reminded about this?', 'hvacb' ) . ' '
                . '<a href="' . esc_url( $optout ) . '" style="color:#6b7280">'
                . esc_html__( 'Stop these reminders', 'hvacb' ) . '</a>.</p>'
            : '';

        $body = '<p style="margin:0 0 6px;font-size:15px;color:#6b7280">' . esc_html( $hello ) . '</p>'
            . '<h1 class="hv-h1" style="margin:0 0 12px;font-size:24px;line-height:1.3;color:#0f172a;font-weight:700">'
            . esc_html( $subject ) . '</h1>'
            . '<p style="margin:0 0 18px">' . esc_html( $line ) . '</p>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"'
            . ' style="background:#fafbfc;border-radius:10px;padding:4px 14px">' . $rows . '</table>'
            . self::cta( $book_url, $also ? __( 'Book now', 'hvacb' ) : __( 'Book this service', 'hvacb' ), $colour )
            . '<p style="margin:22px 0 0">'
            . esc_html__( 'If the timing is wrong, reply to this email and tell us when suits you.', 'hvacb' ) . '</p>'
            . $stop;

        return array(
            'subject' => $subject,
            'html'    => TransactionalLayout::wrap( $brand, $subject, $body ),
        );
    }
}
