<?php
namespace HVACB\Growth;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Referral benefit at native FluentCart checkout. Fixed and capped percentage
 * reduce the first eligible order. Points/free service are deferred until the
 * order is paid AND service completed, never an invented checkout discount.
 */
final class ReferralCheckoutDiscount {
    private static function eligible_minor( array $lines ): int {
        $eligible = 0;
        if ( ! $lines ) { return 0;
        }
        foreach ( $lines as $line ) {
            if ( ! empty( $line['complimentary'] ) ||
                in_array( (string) ( $line['pricing_mode'] ?? '' ),
                    array( 'estimate','subscription' ), true ) ) { return 0;
            }
            $eligible += max( 0, (int) ( $line['line_minor'] ?? 0 ) );
        }
        return $eligible;
    }

    public static function benefit( int $booking_id = 0 ): array {
        $s = ReferralAttribution::settings();
        if ( $booking_id > 0 ) {
            $snapshot = ReferralAttribution::snapshot_for_booking( $booking_id );
            if ( isset( $snapshot['friend'] ) && is_array( $snapshot['friend'] ) ) {
                return $snapshot['friend'];
            }
        }
        return $s['friend_benefit'];
    }

    public static function eligible( string $code, string $email, array $lines,
        int $booking_id = 0, int $other_discounts_minor = 0 ): bool {
        if ( '' === trim( $code ) || $other_discounts_minor > 0 ||
            ! RewardsService::enabled() || ! ReferralAttribution::settings()['referral_enabled'] ) { return false;
        }
        $s = ReferralAttribution::settings();
        $snapshot = $booking_id > 0 ? ReferralAttribution::snapshot_for_booking( $booking_id ) : array();
        $minimum = max( 1, (int) ( $snapshot['min_minor'] ?? $s['referral_min_minor'] ) );
        if ( self::eligible_minor( $lines ) < $minimum ) { return false;
        }
        $reserved = $booking_id > 0 && ReferralAttribution::already_captured( $booking_id, $code );
        if ( ! $reserved && is_wp_error( ReferralAttribution::validate( $code, $email, $booking_id ) ) ) { return false;
        }
        return ReferralBenefitOptions::valid( self::benefit( $booking_id ) );
    }

    public static function calculate( string $code, string $email, array $lines,
        int $booking_id = 0, int $other_discounts_minor = 0 ): int {
        if ( ! self::eligible( $code, $email, $lines, $booking_id, $other_discounts_minor ) ) { return 0;
        }
        return ReferralBenefitOptions::discount_minor(
            self::benefit( $booking_id ), self::eligible_minor( $lines )
        );
    }
}
