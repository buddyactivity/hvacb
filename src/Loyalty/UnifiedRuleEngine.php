<?php
namespace HVACB\Loyalty;

use HVACB\Booking\BookingRepository;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\GrowthEventRepository;
use HVACB\Growth\RewardsService;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Event adapter for opt-in unified rules. The existing GrowthEventRepository and
 * GrowthEngine remain the ONLY award queue; myCred is still the only points ledger.
 * Rules become effective at their creation/activation time, never retroactively.
 */
final class UnifiedRuleEngine {
    public static function register(): void {
        add_action( 'hvacb_order_settled', array( __CLASS__, 'settled' ), 40, 1 );
        // Run again only after OrderReactions persists paid_event_fired. The
        // existing event key makes the two paths idempotent.
        add_action( 'hvacb_order_settlement_committed', array( __CLASS__, 'settlement_committed' ), 40, 1 );
        // A customer may pay before their asynchronous Bit CRM contact exists.
        // Retry on successful CRM linking, guarded by the same settled checks
        // and award idempotency keys; do not invent a customer identity.
        add_action( 'hvacb_crm_synced', array( __CLASS__, 'settlement_committed' ), 40, 1 );
        add_action( 'hvacb_booking_completed', array( __CLASS__, 'completed' ), 40, 1 );
    }

    public static function settled( $data ): void {
        if ( is_array( $data ) ) { self::process_booking( (int) ( $data['booking_id'] ?? 0 ) );
        }
    }

    public static function settlement_committed( $booking_id ): void {
        self::process_booking( (int) $booking_id );
    }

    public static function completed( $data ): void {
        if ( is_array( $data ) ) { self::process_booking( (int) ( $data['id'] ?? 0 ) );
        }
    }

    /** Count visits in chronological order up to THIS booking, not future visits. */
    private static function qualified_visits( string $email, array $include, int $booking_id, string $completed_at ): int {
        global $wpdb;
        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $links = $wpdb->prefix . 'hvacb_order_links';
        $items = $wpdb->prefix . 'hvacb_booking_items';
        $join = '';
        $params = array( $email, $completed_at, $completed_at, $booking_id );
        if ( $include ) {
            $in = implode( ',', array_fill( 0, count( $include ), '%d' ) );
            $join = " INNER JOIN {$items} i ON i.booking_id=b.id AND i.variant_id IN ({$in}) ";
            // Place variation placeholders first because they appear before WHERE.
            $params = array_merge( $include, $params );
        }
        $sql = "SELECT COUNT(DISTINCT b.id) FROM {$bookings} b
            INNER JOIN {$links} l ON l.booking_id=b.id AND l.role='primary'
            {$join}
            WHERE b.customer_email=%s AND b.is_test=0 AND b.status='success'
            AND b.fulfilment_status='completed' AND b.completed_at IS NOT NULL
            AND b.paid_minor>0 AND l.paid_event_fired=1
            AND ( b.completed_at < %s OR ( b.completed_at=%s AND b.id<=%d ) )";
        return max( 0, (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) ) );
    }

    private static function already_awarded( int $contact, string $rule_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_growth_events
             WHERE customer_id=%d AND rule_id=%s AND status NOT IN ('void_refunded','void_cancelled','held_refund_review')",
            $contact, $rule_id
        ) );
    }

    public static function process_booking( int $booking_id ): void {
        if ( $booking_id < 1 || ! RewardsService::enabled() ) { return;
        }
        $rules = array_values( array_filter( UnifiedRuleStore::all(), static function ( $r ) {
            return $r['active'] && 'first_booking' !== $r['trigger'];
        } ) );
        if ( ! $rules ) { return;
        }
        // Highest eligible spending threshold first; other triggers retain stable ordering.
        usort( $rules, static function ( $a, $b ) {
            $left = 'spend' === $a['trigger'];
            $right = 'spend' === $b['trigger'];
            if ( $left && $right ) {
                return ( $b['min_paid_minor'] <=> $a['min_paid_minor'] )
                    ?: strcmp( $a['id'], $b['id'] );
            }
            if ( $left !== $right ) { return $left ? -1 : 1;
            }
            return strcmp( $a['id'], $b['id'] );
        } );
        $repo = new BookingRepository();
        $b = $repo->find( $booking_id );
        if ( ! $b || ! empty( $b['is_test'] ) || 'success' !== (string) ( $b['status'] ?? '' ) ||
            'completed' !== (string) ( $b['fulfilment_status'] ?? '' ) || empty( $b['completed_at'] ) ||
            (int) ( $b['paid_minor'] ?? 0 ) < 1 ) { return;
        }
        $link = $repo->order_link( $booking_id );
        if ( (int) ( $link['paid_event_fired'] ?? 0 ) !== 1 || (int) ( $link['order_id'] ?? 0 ) < 1 ) { return;
        }
        $identity = sanitize_email( (string) ( $b['customer_email'] ?? '' ) );
        if ( ! $identity ) { return;
        }
        $dir = new CustomerDirectory();
        $contact = (int) ( $b['crm_contact_id'] ?? 0 );
        if ( $contact < 1 ) {
            $uid = (int) $dir->user_id_for_email( $identity );
            if ( $uid > 0 ) { $contact = (int) $dir->contact_id_for_user( $uid );
            }
        }
        if ( $contact < 1 ) { return; // Never assign the incentive to an unverified stranger.
        }
        $events = new GrowthEventRepository();
        $base_event = array(
            'event_type' => 'booking_milestone', 'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ),
            'source_id' => $booking_id, 'data' => wp_json_encode( array( 'order_id' => (int) $link['order_id'] ) ),
        );
        if ( 'eligible' !== BookingPointIntegrity::pending_state( $base_event ) ) { return;
        }

        $lines = $repo->items( $booking_id );
        $net_paid = max( 0, (int) $b['paid_minor'] - max( 0, (int) ( $b['tax_minor'] ?? 0 ) ) );
        $full = RewardEligibility::subtotal( $lines );
        $selected_tiers = array();
        foreach ( $rules as $rule ) {
            if ( strcmp( (string) $b['completed_at'], $rule['effective_at'] ) < 0 ) { continue;
            }
            $tier = 'spend' === $rule['trigger'] ? (string) ( $rule['tier_group'] ?? '' ) : '';
            if ( $tier && isset( $selected_tiers[ $tier ] ) ) { continue;
            }
            $key = $tier
                ? 'unified_tier_' . substr( hash( 'sha256', $tier ), 0, 24 ) . '_' . $booking_id
                : 'unified_' . $rule['id'] . '_' . $booking_id;
            if ( $events->find_by_key( $key ) ) {
                if ( $tier ) { $selected_tiers[ $tier ] = true;
                }
                continue;
            }
            $eligible = RewardEligibility::subtotal( $lines, $rule['include'], $rule['exclude'] );
            if ( ( $rule['include'] || $rule['exclude'] ) && $eligible < 1 ) { continue;
            }
            $paid = ( $rule['include'] || $rule['exclude'] )
                ? ( $full > 0 ? intdiv( $net_paid * $eligible, $full ) : 0 )
                : $net_paid;
            if ( $paid < 1 ) { continue;
            }
            $visits = 0;
            if ( in_array( $rule['trigger'], array( 'visit', 'service_visits' ), true ) ) {
                $visits = self::qualified_visits( $identity, 'service_visits' === $rule['trigger'] ? $rule['include'] : array(), $booking_id, (string) $b['completed_at'] );
            }
            // Shared with the no-write loyalty scenario preview to keep numeric
            // visit and spending qualification exactly aligned with production.
            if ( ! LoyaltyRuleEligibility::qualifies( $rule, $paid, $visits ) ) { continue;
            }
            if ( $rule['max_per_customer'] > 0 && self::already_awarded( $contact, $rule['id'] ) >= $rule['max_per_customer'] ) { continue;
            }
            $data = array( 'order_id' => (int) $link['order_id'], 'rule' => $rule['id'],
                'rule_version' => $rule['version'], 'visit' => $visits );
            if ( 'points' === $rule['kind'] ) {
                \HVACB\Loyalty\Services::engine()->award(
                    $contact, $key, 'booking_milestone', $booking_id, $rule['points'], $rule['id'], $data
                );
            } else {
                $reward = (string) $rule['reward'];
                // Record a durable native pending reward even if the customer does not yet
                // have a portal account; existing GrowthEngine handles eventual release.
                $data['reward'] = $reward;
                $events->create( array(
                    'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ),
                    'event_key' => $key, 'event_type' => 'booking_milestone', 'customer_id' => $contact,
                    'source_id' => $booking_id, 'rule_id' => $rule['id'],
                    'status' => 'pending_reward', 'points' => 0, 'data' => wp_json_encode( $data ),
                ) );
                \HVACB\Loyalty\Services::engine()->process_pending_for_contact( $contact );
            }
            // Only one tier from this group can be awarded for the same booking.
            if ( $tier && $events->find_by_key( $key ) ) { $selected_tiers[ $tier ] = true;
            }
        }
    }
}
