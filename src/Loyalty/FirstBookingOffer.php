<?php
namespace HVACB\Loyalty;

use HVACB\Catalogue\LineResolver;
use HVACB\Growth\RewardsService;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Checkout-only unified reward: free service IN the customer's first eligible
 * booking, not a voucher issued after it.
 *
 * The customer opts in: they add the service to their cart like any other, and
 * this makes one unit of it free. Nothing is ever added to a booking that the
 * customer did not choose, so the cart, the folded summary, the totals and the
 * order all show the same lines.
 *
 * The free unit takes no extra appointment time: the service is carried out
 * within the visit the customer already booked.
 */
final class FirstBookingOffer {
    /** An active in-order offer requires serializing booking creation by verified email. */
    public static function enabled(): bool {
        if ( ! RewardsService::enabled() ) { return false;
        }
        foreach ( UnifiedRuleStore::all() as $rule ) {
            if ( $rule['active'] && 'first_booking' === $rule['trigger'] && 'in_order' === $rule['delivery'] ) { return true;
            }
        }
        return false;
    }

    /**
     * MySQL advisory lock serializes the eligibility check and booking insert.
     * On contention/error we reject rather than silently drop an advertised gift.
     */
    public static function with_customer_lock( string $email, callable $work ) {
        if ( ! self::enabled() || ! is_email( $email ) ) { return $work();
        }
        global $wpdb;
        $key = 'hvacb_first_' . substr( hash( 'sha256', get_current_blog_id() . ':' . strtolower( trim( $email ) ) ), 0, 40 );
        $locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $key, 8 ) );
        if ( '1' !== (string) $locked ) {
            return new \WP_Error( 'first_booking_busy', __( 'Another booking for this customer is being processed. Please retry shortly.', 'hvacb' ) );
        }
        try {
            return $work();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
        }
    }

    /** The first-order spend condition is strict: 2000.00 does not qualify. */
    public static function above_threshold( int $amount_minor, int $threshold_minor ): bool {
        return $amount_minor > max( 0, $threshold_minor );
    }

    /**
     * Whether this cart, for this email, would get the free service. The booking
     * sheet asks so it can offer the service rather than guess at the rules.
     *
     * @param array[] $lines lines resolved from the catalogue (never browser prices)
     */
    public static function offer( array $lines, string $email, bool $recurring, bool $enquiry ): ?array {
        // An estimate-priced service in the cart is fine: it only blocks the gift when the
        // booking actually starts as an enquiry, because an enquiry has no order to give it in.
        if ( ! RewardsService::enabled() || $recurring || $enquiry || ! is_email( $email ) ) { return null;
        }
        $found = self::rule_and_reward();
        if ( ! $found ) { return null;
        }
        list( $rule, $gift ) = $found;
        $gift_vid = (int) $gift['variation_id'];

        // A free service is NOT allowed to qualify itself for the spending threshold.
        $paid_lines = array_values( array_filter( $lines, static function ( $line ) use ( $gift_vid ) {
            return (int) ( $line['variant_id'] ?? 0 ) !== $gift_vid;
        } ) );
        $qualifying = RewardEligibility::subtotal( $paid_lines, $rule['include'], $rule['exclude'] );
        if ( ! self::above_threshold( $qualifying, (int) $rule['min_paid_minor'] ) ) { return null;
        }
        if ( self::has_booked_before( $email ) ) { return null;
        }
        return array( 'variant_id' => $gift_vid, 'min_paid_minor' => (int) $rule['min_paid_minor'] );
    }

    /**
     * Make one unit of the gift service free, when the customer put it in their cart
     * and this booking qualifies. Carts without it are returned untouched: the offer
     * is shown in the booking sheet and the customer chooses it there.
     */
    public static function append( array $lines, string $email, LineResolver $resolver, bool $recurring, bool $enquiry ): array {
        $offer = self::offer( $lines, $email, $recurring, $enquiry );
        if ( ! $offer ) { return $lines;
        }
        $gift_vid = (int) $offer['variant_id'];

        $index = null;
        foreach ( $lines as $i => $line ) {
            if ( (int) ( $line['variant_id'] ?? 0 ) === $gift_vid ) { $index = $i; break; }
        }
        if ( null === $index ) { return $lines;                                  // the customer did not ask for it
        }
        $chosen = $lines[ $index ];
        if ( 'fixed' !== ( $chosen['pricing_mode'] ?? '' ) ) { return $lines;
        }

        // One of the requested units becomes complimentary; the rest stay payable.
        $qty = (int) $chosen['quantity'];
        if ( $qty > 1 ) {
            $lines[ $index ]['quantity']   = $qty - 1;
            $lines[ $index ]['line_minor'] = (int) $chosen['unit_minor'] * ( $qty - 1 );
        } else {
            unset( $lines[ $index ] );
        }

        $free = $chosen;
        $free['regular_minor']    = (int) $chosen['unit_minor'];
        $free['unit_minor']       = 0;
        $free['line_minor']       = 0;
        $free['quantity']         = 1;
        $free['duration_minutes'] = 0;   // carried out within the visit the customer already booked
        $free['complimentary']    = true;
        // The label travels with the saved booking line: admin, emails and invoice all explain the zero.
        $free['name']             = RewardLabels::free_name( (string) $chosen['name'], (int) $chosen['unit_minor'] );
        $lines[] = $free;
        return array_values( $lines );
    }

    /** The active in-order first-booking rule and the free_addon reward it gives. */
    private static function rule_and_reward(): ?array {
        foreach ( UnifiedRuleStore::all() as $candidate ) {
            if ( ! $candidate['active'] || 'first_booking' !== $candidate['trigger'] ||
                'in_order' !== $candidate['delivery'] || 'reward' !== $candidate['kind'] ) { continue;
            }
            foreach ( (array) RewardsService::configuration()['rewards'] as $reward ) {
                if ( (string) ( $reward['id'] ?? '' ) === $candidate['reward'] &&
                    ! empty( $reward['active'] ) && 'free_addon' === ( $reward['type'] ?? '' ) &&
                    (int) ( $reward['variation_id'] ?? 0 ) > 0 ) {
                    return array( $candidate, $reward );
                }
            }
        }
        return null;
    }

    /** What counts as "not a first booking" for this email. */
    private static function has_booked_before( string $email ): bool {
        global $wpdb;
        $existing = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT b.id) FROM {$wpdb->prefix}hvacb_bookings b
             LEFT JOIN {$wpdb->prefix}hvacb_order_links l
               ON l.booking_id=b.id AND l.role='primary'
             WHERE b.customer_email=%s AND b.is_test=0
               AND ( b.status NOT IN ('failed','cancelled')
                 OR l.order_id>0 OR b.paid_minor>0 OR b.fulfilment_status='completed' )", $email
        ) );
        return $existing > 0;
    }
}
