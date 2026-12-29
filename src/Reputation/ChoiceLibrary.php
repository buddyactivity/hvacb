<?php
namespace HVACB\Reputation;

use HVACB\Booking\BookingRepository;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/** Balanced, language-neutral private feedback facts; never used to generate Google review prose. */
final class ChoiceLibrary {
    public static function service( array $booking ): string {
        $rows = ( new BookingRepository() )->items( (int) $booking['id'] );
        $names = array();
        foreach ( $rows as $row ) {
            $name = ServiceContext::plain( (string) ( $row['product_name'] ?? '' ) );
            if ( $name && ! in_array( $name, $names, true ) ) { $names[] = $name;
            }
        }
        return $names ? implode( ', ', array_slice( $names, 0, 2 ) ) : __( 'my service', 'hvacb' );
    }

    public static function groups( array $booking, ?array $context = null ): array {
        $base = self::base_groups( $booking, $context );
        return QuestionConfig::apply( $base, (int) ( $context['product_id'] ?? 0 ) );
    }

    public static function base_groups( array $booking, ?array $context = null ): array {
        $industry = BusinessContext::type();
        $context = $context ?: ServiceContext::resolve( $booking, 'default' );
        $service = (string) $context['label'];
        $terms = array();
        $product_id = (int) ( $context['product_id'] ?? 0 );
        if ( $product_id ) {
            $cats = get_the_terms( $product_id, 'product-categories' );
            if ( is_array( $cats ) ) { foreach ( $cats as $cat ) { $terms[] = (string) $cat->slug;
            }
            }
        }
        $service_search = $service . ' ' . implode( ' ', array_unique( $terms ) );
        $kind = 'generic';
        if ( 'hvac' === $industry ) {
            $kind = preg_match( '/repair|fix|troubleshoot|diagnos/i', $service_search ) ? 'repair' : 'hvac';
        } elseif ( 'salon' === $industry ) {
            $kind = 'salon';
        } elseif ( 'plumber' === $industry ) {
            $kind = 'plumber';
        } elseif ( 'automotive' === $industry ) {
            $kind = 'automotive';
        } elseif ( 'restaurant' === $industry || 'cafe' === $industry ) {
            $kind = 'hospitality';
        } elseif ( 'pet-services' === $industry || 'pet-clinic' === $industry ) {
            $kind = 'pet';
        } elseif ( 'electrician' === $industry ) {
            $kind = 'repair';
        } elseif ( 'packers-movers' === $industry ) {
            $kind = 'moving';
        }

        $groups = array(
            array( 'id' => 'arrival', 'question' => __( 'How was the timing?', 'hvacb' ), 'options' => array(
                self::item( 'arrival_as_planned', __( 'It started at the expected time', 'hvacb' ), __( 'The service started at the expected time.', 'hvacb' ) ),
                self::item( 'arrival_late', __( 'It started later than expected', 'hvacb' ), __( 'The service started later than expected.', 'hvacb' ), true ),
            ) ),
            array( 'id' => 'communication', 'question' => __( 'How was the communication?', 'hvacb' ), 'options' => array(
                self::item( 'clear_explanation', __( 'The work was explained clearly', 'hvacb' ), __( 'The work was explained clearly.', 'hvacb' ) ),
                self::item( 'unclear_explanation', __( 'I needed a clearer explanation', 'hvacb' ), __( 'I would have appreciated a clearer explanation of the work.', 'hvacb' ), true ),
            ) ),
        );
        $result = array(
            'hvac' => array( 'question' => __( 'How was the AC after the service?', 'hvacb' ),
                'positive' => array( 'cooling_improved', __( 'The cooling improved', 'hvacb' ), __( 'The cooling improved after the service.', 'hvacb' ) ),
                'negative' => array( 'cooling_issue', __( 'The cooling issue remained', 'hvacb' ), __( 'The cooling issue remained after the service.', 'hvacb' ) ) ),
            'repair' => array( 'question' => __( 'What happened with the problem?', 'hvacb' ),
                'positive' => array( 'problem_resolved', __( 'The problem was resolved', 'hvacb' ), __( 'The problem was resolved after the visit.', 'hvacb' ) ),
                'negative' => array( 'problem_remained', __( 'The problem remained', 'hvacb' ), __( 'The problem remained after the visit.', 'hvacb' ) ) ),
            'plumber' => array( 'question' => __( 'What happened after the plumbing work?', 'hvacb' ),
                'positive' => array( 'leak_resolved', __( 'The issue was resolved', 'hvacb' ), __( 'The plumbing issue was resolved.', 'hvacb' ) ),
                'negative' => array( 'leak_remained', __( 'The issue remained', 'hvacb' ), __( 'The plumbing issue remained after the visit.', 'hvacb' ) ) ),
            'salon' => array( 'question' => __( 'How was the result?', 'hvacb' ),
                'positive' => array( 'style_matched', __( 'The result matched my request', 'hvacb' ), __( 'The result matched what I requested.', 'hvacb' ) ),
                'negative' => array( 'style_different', __( 'The result differed from my request', 'hvacb' ), __( 'The result was different from what I requested.', 'hvacb' ) ) ),
            'automotive' => array( 'question' => __( 'How was the vehicle afterward?', 'hvacb' ),
                'positive' => array( 'vehicle_issue_fixed', __( 'The reported issue was resolved', 'hvacb' ), __( 'The reported vehicle issue was resolved.', 'hvacb' ) ),
                'negative' => array( 'vehicle_issue_remains', __( 'The reported issue remained', 'hvacb' ), __( 'The reported vehicle issue remained.', 'hvacb' ) ) ),
            'hospitality' => array( 'question' => __( 'How was your visit?', 'hvacb' ),
                'positive' => array( 'visit_as_expected', __( 'The visit met my expectations', 'hvacb' ), __( 'The visit met my expectations.', 'hvacb' ) ),
                'negative' => array( 'visit_below_expected', __( 'Something did not meet expectations', 'hvacb' ), __( 'Some parts of the visit did not meet my expectations.', 'hvacb' ) ) ),
            'pet' => array( 'question' => __( 'How did the appointment go?', 'hvacb' ),
                'positive' => array( 'pet_care_clear', __( 'The care was explained clearly', 'hvacb' ), __( 'The care was explained clearly.', 'hvacb' ) ),
                'negative' => array( 'pet_care_concern', __( 'I still have a concern', 'hvacb' ), __( 'I still have a concern following the appointment.', 'hvacb' ) ) ),
            'moving' => array( 'question' => __( 'How did the move go?', 'hvacb' ),
                'positive' => array( 'move_as_expected', __( 'The move went as expected', 'hvacb' ), __( 'The move went as expected.', 'hvacb' ) ),
                'negative' => array( 'move_issue', __( 'I noticed an issue after the move', 'hvacb' ), __( 'I noticed an issue after the move.', 'hvacb' ) ) ),
            'generic' => array( 'question' => __( 'How was the outcome?', 'hvacb' ),
                'positive' => array( 'outcome_expected', __( 'The result matched my expectations', 'hvacb' ), __( 'The result matched my expectations.', 'hvacb' ) ),
                'negative' => array( 'outcome_concern', __( 'I still have a concern', 'hvacb' ), __( 'I still have a concern after the service.', 'hvacb' ) ) ),
        );
        $r = $result[ $kind ] ?? $result['generic'];
        $groups[] = array( 'id' => 'outcome', 'question' => $r['question'], 'options' => array(
            self::item( $r['positive'][0], $r['positive'][1], $r['positive'][2] ),
            self::item( $r['negative'][0], $r['negative'][1], $r['negative'][2], true ),
        ) );
        $groups[] = array( 'id' => 'care', 'question' => __( 'Was the service area left as expected?', 'hvacb' ), 'options' => array(
            self::item( 'area_cared', __( 'Yes, the area was left tidy', 'hvacb' ), __( 'The service area was left tidy.', 'hvacb' ) ),
            self::item( 'area_not_cared', __( 'No, the area needed more attention', 'hvacb' ), __( 'The service area needed more attention afterward.', 'hvacb' ), true ),
        ) );
        return $groups;
    }

    private static function item( string $id, string $label, string $sentence, bool $concern = false ): array {
        return array( 'id' => $id, 'label' => $label, 'sentence' => '', 'concern' => $concern );
    }

    /** Trusted IDs only. Prevents arbitrary issue text from anonymous request bodies. */
    public static function selected( array $booking, array $keys, ?array $context = null ): array {
        $allowed = array();
        foreach ( self::groups( $booking, $context ) as $group ) {
            foreach ( $group['options'] as $choice ) { $allowed[ $choice['id'] ] = $choice;
            }
        }
        $out = array();
        foreach ( array_unique( array_map( 'sanitize_key', $keys ) ) as $id ) {
            if ( isset( $allowed[ $id ] ) ) { $out[] = $allowed[ $id ];
            }
        }
        return $out;
    }
}
