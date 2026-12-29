<?php
namespace HVACB\Reputation;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Customer may correct which service they discuss; a selection never changes the original booking/order. */
final class ServiceContext {
    public static function booked( array $booking ): array {
        $out = array();
        $items = ( new BookingRepository() )->items( (int) ( $booking['id'] ?? 0 ) );
        foreach ( (array) $items as $row ) {
            $name = sanitize_text_field( (string) ( $row['product_name'] ?? '' ) );
            if ( '' === $name ) { continue;
            }
            $id = (int) ( $row['id'] ?? 0 );
            if ( $id < 1 ) { continue;
            }
            $key = 'item_' . $id;
            $out[ $key ] = array(
                'key' => $key, 'label' => self::short( $name ), 'product_id' => (int) ( $row['product_id'] ?? 0 ),
                'origin' => 'booked',
            );
        }
        if ( ! $out ) {
            $out['booking'] = array( 'key' => 'booking', 'label' => __( 'My booked service', 'hvacb' ), 'product_id' => 0, 'origin' => 'booked' );
        }
        return array_values( $out );
    }

    /**
     * WordPress get_the_title() can contain &#038; even when the title stores &.
     * Booking and FluentCart names must be plain UTF-8 data in JSON, not HTML markup.
     * Keep output escaping at the HTML renderer instead of double-escaping stored names.
     */
    public static function plain( string $text ): string {
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return trim( sanitize_text_field( $text ) );
    }

    private static function short( string $text ): string {
        $text = self::plain( $text );
        return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 110 ) : substr( $text, 0, 110 );
    }

    public static function resolve( array $booking, string $key, string $other = '' ): array {
        foreach ( self::booked( $booking ) as $option ) {
            if ( hash_equals( (string) $option['key'], $key ) ) { return $option;
            }
        }
        if ( 'other' === $key ) {
            $name = self::short( $other );
            return array( 'key' => 'other', 'label' => '' !== $name ? $name : __( 'Another service', 'hvacb' ),
                'product_id' => 0, 'origin' => 'customer_reported' );
        }
        $options = self::booked( $booking );
        return $options[0];
    }

    /** Real FluentCart product used for owner's preview/editor, never writes a product. */
    public static function preview( int $product_id = 0 ): array {
        if ( $product_id > 0 && 'fluent-products' === get_post_type( $product_id ) ) {
            return array( 'key' => 'preview_' . $product_id, 'label' => self::short( (string) get_the_title( $product_id ) ),
                'product_id' => $product_id, 'origin' => 'preview' );
        }
        return array( 'key' => 'preview', 'label' => __( 'Example service', 'hvacb' ), 'product_id' => 0, 'origin' => 'preview' );
    }

    public static function is_valid_product( int $product_id ): bool {
        return $product_id > 0 && 'fluent-products' === get_post_type( $product_id );
    }

    public static function products(): array {
        return (array) get_posts( array( 'post_type' => 'fluent-products', 'post_status' => 'publish',
            'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC', 'fields' => 'ids' ) );
    }
}
