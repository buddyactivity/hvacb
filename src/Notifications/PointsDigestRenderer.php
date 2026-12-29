<?php
/** Pure HTML formatter for a single combined booking-points notice.
 * Disabled until the PointsDigestBridge is deliberately enabled.
 */
namespace HVACB\Notifications;

final class PointsDigestRenderer {
    public static function render( array $ready, string $bookingReference, string $customerName, string $balanceText ): array {
        if ( ( $ready['state'] ?? '' ) !== 'ready' || (int) ( $ready['total_points'] ?? 0 ) < 1 ) {
            throw new \InvalidArgumentException( 'digest_not_ready' );
        }
        $reference = trim( preg_replace( '/[\r\n\x00-\x1F\x7F]+/u', ' ', strip_tags( $bookingReference ) ) ?? '' );
        if ( $reference === '' ) { throw new \InvalidArgumentException( 'missing_reference' );
        }
        $total = (int) $ready['total_points'];
        $clean = static fn( string $s ): string => htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
        $html = '<p>Hello ' . $clean( $customerName ) . ',</p>';
        $html .= '<p>Thank you for your visit. You earned <strong>' . $total . ' points</strong> for booking ' . $clean( $reference ) . '.</p>';
        $html .= '<table role="presentation" cellpadding="6" style="border-collapse:collapse;width:100%;max-width:520px">';
        $html .= '<thead><tr><th scope="col" style="text-align:left">How you earned points</th><th scope="col" style="text-align:right">Points</th></tr></thead><tbody>';
        $sum = 0;
        foreach ( (array) ( $ready['breakdown'] ?? array() ) as $part ) {
            $points = (int) ( $part['points'] ?? 0 );
            if ( $points < 1 ) { throw new \InvalidArgumentException( 'invalid_breakdown' );
            }
            $sum += $points;
            $html .= '<tr><td>' . $clean( (string) ( $part['label'] ?? 'Milestone bonus' ) ) . '</td><td style="text-align:right">+' . $points . '</td></tr>';
        }
        if ( $sum !== $total ) { throw new \InvalidArgumentException( 'breakdown_total_mismatch' );
        }
        $html .= '</tbody><tfoot><tr><th style="text-align:left">Total earned</th><th style="text-align:right">+' . $total . '</th></tr></tfoot></table>';
        if ( trim( $balanceText ) !== '' ) { $html .= '<p>Your account balance is ' . $clean( $balanceText ) . '.</p>';
        }
        return array( 'subject' => 'You earned ' . $total . ' points for booking ' . $reference, 'html' => $html );
    }
}
