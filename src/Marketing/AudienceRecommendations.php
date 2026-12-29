<?php
namespace HVACB\Marketing;

use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/**
 * Evidence-led, read-only suggestions. Never overwrite the owner's settings.
 * Industry values are labelled guidance; observed values require minimum data.
 */
final class AudienceRecommendations {
    const REVISIT_GUIDES = array(
        'salon' => 45, 'pet-services' => 30, 'pet-clinic' => 90,
        'driving-school' => 60, 'pest-control' => 90, 'automotive' => 180,
        'hvac' => 365, 'electrician' => 365, 'plumber' => 365,
        'lawyer' => 365, 'photographer' => 365, 'real-estate' => 365,
        'restaurant' => 30, 'cafe' => 14, 'retail' => 90,
        'generic' => 90,
    );
    const FREQUENCY_GUIDES = array(
        'salon' => 4, 'pet-services' => 4, 'pet-clinic' => 3,
        'driving-school' => 8, 'automotive' => 3, 'pest-control' => 3,
        'hvac' => 2, 'electrician' => 2, 'plumber' => 2,
        'lawyer' => 2, 'photographer' => 2, 'real-estate' => 2,
        'generic' => 3,
    );

    private static function median( array $xs ): ?int {
        if ( ! $xs ) { return null;
        }
        sort( $xs, SORT_NUMERIC );
        $n = count( $xs );
        $i = (int) floor( $n / 2 );
        return (int) round( $n % 2 ? $xs[ $i ] : ( $xs[ $i - 1 ] + $xs[ $i ] ) / 2 );
    }

    public static function report(): array {
        global $wpdb;
        $industry = BusinessContext::type();
        $bid = BusinessContext::business_id();
        $guide = (int) ( self::REVISIT_GUIDES[ $industry ] ?? 90 );
        $frequent = (int) ( self::FREQUENCY_GUIDES[ $industry ] ?? 3 );
        $out = array(
            'revisit_days' => array( 'value' => $guide, 'source' => 'industry_guidance', 'confidence' => 'provisional',
                'description' => 'Broad starting point only. Different services can have different return cycles.' ),
            'frequent_booking_count' => array( 'value' => $frequent, 'source' => 'industry_guidance', 'confidence' => 'provisional' ),
            'high_value_spend' => null, 'vip_spend' => null,
            'service_repeat_cycles' => array(), 'sample' => array( 'qualifying_completed_visits' => 0, 'repeat_intervals' => 0 ),
            'notes' => array( 'No recommendation changes an owner setting automatically.',
                'Spend figures based on HVACB booking payments are not yet fully reconciled against refunds or standalone purchases.' ),
        );
        if ( ! $bid ) { return $out;
        }
        $b = $wpdb->prefix . 'hvacb_bookings';
        $count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$b} WHERE business_id=%d AND is_test=0 AND status='success' AND fulfilment_status='completed' AND completed_at IS NOT NULL", $bid ) );
        $out['sample']['qualifying_completed_visits'] = $count;

        if ( $count >= 20 ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT b.customer_email,
                    SUM(GREATEST(0,b.paid_minor - COALESCE((
                        SELECT MAX(o.total_refund) FROM {$wpdb->prefix}hvacb_order_links l
                        JOIN {$wpdb->prefix}fct_orders o ON o.id=l.order_id
                        WHERE l.booking_id=b.id AND l.role='primary'
                    ),0))) AS amount
                 FROM {$b} b WHERE b.business_id=%d AND b.is_test=0 AND b.status='success' AND b.paid_minor>0
                 GROUP BY b.customer_email HAVING amount>0 LIMIT 5001", $bid ), ARRAY_A ) ?: array();
            if ( count( $rows ) >= 20 && count( $rows ) <= 5000 ) {
                $vals = array_map( static function ( $r ) { return (int) $r['amount']; }, $rows );
                sort( $vals, SORT_NUMERIC );
                $n = count( $vals );
                $decimals = \HVACB\Support\Currency::decimals();
                $high = round( $vals[ (int) floor( ( $n - 1 ) * 0.80 ) ] / ( 10 ** $decimals ), $decimals );
                $vip = round( $vals[ (int) floor( ( $n - 1 ) * 0.90 ) ] / ( 10 ** $decimals ), $decimals );
                if ( $vip > 0 && $vip >= $high ) {
                    $out['high_value_spend'] = array( 'value' => $high, 'source' => 'observed_customer_spend_80th_percentile', 'confidence' => 'indicative', 'sample_customers' => $n );
                    $out['vip_spend'] = array( 'value' => $vip, 'source' => 'observed_customer_spend_90th_percentile', 'confidence' => 'indicative', 'sample_customers' => $n );
                }
            }
        }

        $items = $wpdb->prefix . 'hvacb_booking_items';
        $history = $wpdb->get_results( $wpdb->prepare(
            "SELECT i.product_id, b.customer_email, DATE(b.completed_at) AS service_day
             FROM {$b} b JOIN {$items} i ON i.booking_id=b.id AND i.business_id=b.business_id
             WHERE b.business_id=%d AND b.is_test=0 AND b.status='success'
             AND b.fulfilment_status='completed' AND b.completed_at IS NOT NULL AND i.product_id>0
             ORDER BY i.product_id, b.customer_email, b.completed_at LIMIT 5000", $bid ), ARRAY_A ) ?: array();
        $last = $gaps = $gaps_all = array();
        foreach ( $history as $row ) {
            $id = (int) $row['product_id'];
            $key = $id . ':' . strtolower( (string) $row['customer_email'] );
            $day = (string) $row['service_day'];
            if ( isset( $last[ $key ] ) && $day > $last[ $key ] ) {
                $days = (int) floor( ( strtotime( $day . ' UTC' ) - strtotime( $last[ $key ] . ' UTC' ) ) / DAY_IN_SECONDS );
                if ( $days >= 7 && $days <= 3650 ) {
                    $gaps[ $id ][] = $days;
                    $gaps_all[] = $days;
                }
            }
            $last[ $key ] = $day;
        }
        $out['sample']['repeat_intervals'] = count( $gaps_all );
        if ( count( $gaps_all ) >= 12 ) {
            $out['revisit_days'] = array( 'value' => self::median( $gaps_all ), 'source' => 'observed_service_repeat_intervals', 'confidence' => 'indicative', 'sample_intervals' => count( $gaps_all ) );
        }
        foreach ( $gaps as $id => $values ) {
            if ( count( $values ) >= 6 ) {
                $out['service_repeat_cycles'][ (string) $id ] = array(
                    'days' => self::median( $values ), 'source' => 'observed_product_repeat_intervals',
                    'sample_intervals' => count( $values ), 'confidence' => 'indicative',
                );
            }
        }
        return $out;
    }
}
