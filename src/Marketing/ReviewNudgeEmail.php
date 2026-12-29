<?php
/**
 * The one review follow-up email.
 *
 * Body only: the branded shell, the brand colour and the readable text colour
 * all come from TransactionalLayout, so this reads as the same brand as every
 * other transactional email and holds no copy of that logic.
 *
 * The copy is deliberately light. This is a second ask, and a second ask that
 * sounds demanding costs more goodwill than the review is worth: it thanks
 * first, asks once, says how long it takes, and offers the private route for
 * anyone whose job did not go well.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Notifications\TransactionalLayout;

defined( 'ABSPATH' ) || exit;

final class ReviewNudgeEmail {

    /**
     * @param array<string,mixed> $booking One booking row.
     * @param string              $link    The signed Feedback link for this booking.
     * @param array<string,mixed> $brand   From CampaignBuilder::brand().
     * @param string              $service The service label, resolved the same way
     *                                     the invitation resolves it. Empty is fine:
     *                                     the copy simply drops the service name.
     * @return array{subject:string,html:string}
     */
    public static function build( array $booking, string $link, array $brand, string $service = '' ): array {
        $colour   = EmailBrand::hex( (string) ( $brand['color'] ?? '' ) ) ?: EmailBrand::FALLBACK;
        $on       = EmailBrand::on_color( $colour );
        $business = (string) ( $brand['name'] ?? get_bloginfo( 'name' ) );

        $service = trim( $service );
        if ( '' === $service ) {
            $service = trim( (string) ( $booking['service_name'] ?? '' ) );
        }
        $first = ServiceDueEmail::first_name( (string) ( $booking['customer_name'] ?? '' ) );

        $subject = '' !== $service
            /* translators: %s: service name. */
            ? sprintf( __( 'How did we do with your %s?', 'hvacb' ), $service )
            : __( 'How did we do?', 'hvacb' );

        $hello = '' !== $first
            /* translators: %s: first name. */
            ? sprintf( __( 'Hello %s,', 'hvacb' ), $first )
            : __( 'Hello,', 'hvacb' );

        $thanks = '' !== $service
            /* translators: 1: business name, 2: service name. */
            ? sprintf( __( 'Thank you for choosing %1$s for your %2$s.', 'hvacb' ), $business, $service )
            /* translators: %s: business name. */
            : sprintf( __( 'Thank you for choosing %s.', 'hvacb' ), $business );

        $optout = ServiceReminderOptOut::link( (string) ( $booking['customer_email'] ?? '' ), 'followups' );
        $stop   = '' !== $optout
            ? '<p style="margin:14px 0 0;font-size:14px;color:#6b7280">'
                . esc_html__( 'Would you rather we did not ask?', 'hvacb' ) . ' '
                . '<a href="' . esc_url( $optout ) . '" style="color:#6b7280">'
                . esc_html__( 'Stop these requests', 'hvacb' ) . '</a>.</p>'
            : '';

        $body = '<p style="margin:0 0 6px;font-size:15px;color:#6b7280">' . esc_html( $hello ) . '</p>'
            . '<h1 class="hv-h1" style="margin:0 0 12px;font-size:24px;line-height:1.3;color:#0f172a;font-weight:700">'
            . esc_html( $subject ) . '</h1>'
            . '<p style="margin:0 0 10px">' . esc_html( $thanks ) . '</p>'
            . '<p style="margin:0">'
            . esc_html__( 'If you have a minute, we would value hearing how it went. A few words help other people in your area choose with confidence, and they tell us what to keep doing.', 'hvacb' )
            . '</p>'
            . '<p style="margin:22px 0 0"><a href="' . esc_url( $link ) . '"'
            . ' style="display:inline-block;background:' . esc_attr( $colour ) . ';color:' . esc_attr( $on ) . ';'
            . 'font-weight:700;font-size:16px;line-height:1.3;text-decoration:none;padding:15px 30px;border-radius:12px">'
            . esc_html__( 'Share your experience', 'hvacb' ) . '</a></p>'
            . '<p style="margin:14px 0 0;font-size:14px;color:#6b7280">'
            . esc_html__( 'It takes about a minute, and we will help you put it into words.', 'hvacb' ) . '</p>'
            . '<p style="margin:18px 0 0">'
            . esc_html__( 'If something was not right, the same link lets you tell our team privately instead. We would rather hear it from you first.', 'hvacb' )
            . '</p>'
            . $stop;

        return array(
            'subject' => $subject,
            'html'    => TransactionalLayout::wrap( $brand, $subject, $body ),
        );
    }
}
