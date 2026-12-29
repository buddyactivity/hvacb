<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Single source of truth for FluentCart variation eligibility.
 * Never uses browser-supplied prices to award or redeem loyalty benefits.
 */
final class RewardEligibility {
    public static function ids( $raw ): array {
        if ( ! is_array( $raw ) ) { return array();
        }
        return array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
    }

    /** Catalogue-resolved lines or stored HVACB booking items, all money in minor units. */
    public static function subtotal( array $lines, array $include = array(), array $exclude = array() ): int {
        $include = self::ids( $include );
        $exclude = self::ids( $exclude );
        $sum = 0;
        foreach ( $lines as $line ) {
            if ( ! is_array( $line ) ) { continue;
            }
            $id = (int) ( $line['variant_id'] ?? $line['variation_id'] ?? 0 );
            if ( $id < 1 || ( $include && ! in_array( $id, $include, true ) ) ||
                ( $exclude && in_array( $id, $exclude, true ) ) ) { continue;
            }
            $minor = isset( $line['line_minor'] ) ? (int) $line['line_minor'] :
                (int) ( $line['unit_minor'] ?? 0 ) * max( 0, (int) ( $line['quantity'] ?? 1 ) );
            $sum += max( 0, $minor );
        }
        return $sum;
    }

    /** Keep the portion of post-discount spend that qualifies; never exceed actual paid spend. */
    public static function paid_portion( int $paid_minor, int $tax_minor, array $lines, array $include ): int {
        $net_paid = max( 0, $paid_minor - max( 0, $tax_minor ) );
        if ( ! $include ) { return $net_paid;
        }
        $all = self::subtotal( $lines );
        $eligible = self::subtotal( $lines, $include );
        if ( $all < 1 || $eligible < 1 ) { return 0;
        }
        // Integer-only proportional allocation; no tax or plan-covered amounts added back.
        return min( $net_paid, intdiv( $net_paid * $eligible, $all ) );
    }
}
