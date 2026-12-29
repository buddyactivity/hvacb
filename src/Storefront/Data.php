<?php
namespace HVACB\Storefront;

use HVACB\Catalogue\BookableCatalogue;
use HVACB\Catalogue\Merchandising;
use HVACB\Catalogue\MerchandisingStore;
use HVACB\Core\TerminologyRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view-model for the storefront: everything the sections print, gathered once. It holds
 * no business rules of its own and the templates run no queries. Products are shaped by ProductView;
 * sections by Merchandising.
 */
final class Data {
	private static $memo = null;

	/** A product that is sold only as a recurring subscription (every option recurs). */
	public static function is_subscription( array $p ): bool {
		if ( 'subscription' === (string) ( $p['pricing_mode'] ?? '' ) ) {
			return true;
		}
		$v = (array) ( $p['variants'] ?? array() );
		if ( ! $v ) {
			return false;
		}
		foreach ( $v as $o ) {
			if ( 'subscription' !== (string) ( $o['pricing_mode'] ?? '' ) ) {
				return false;
			}
		}
		return true;
	}

	public static function get(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		$state   = MerchandisingStore::get();
		$catalog = array();
		$by_id   = array();
		foreach ( BookableCatalogue::products() as $p ) {
			$where         = Merchandising::placements( $state, $p['product_id'] );
			$p['is_offer'] = in_array( 'offers', $where, true );
			$p['featured'] = in_array( 'featured', $where, true );
			$catalog[]     = $p;
			$by_id[ $p['product_id'] ] = $p;
		}
		$sections = Merchandising::build( $state, $by_id );
		$combos   = array_values( array_filter( $catalog, static function ( $p ) { return 'combo' === $p['type']; } ) );
		$others   = array_values( array_filter( $catalog, static function ( $p ) { return 'combo' !== $p['type']; } ) );
		// Subscription products get their own home page section, below Service plans.
		$subs     = array_values( array_filter( $others, array( __CLASS__, 'is_subscription' ) ) );
		$services = array_values( array_filter( $others, static function ( $p ) { return ! self::is_subscription( $p ); } ) );
		// A plan can keep the product it is sold through out of the services list (Plans > Bought as).
		$hidden   = \HVACB\Plans\PlanGrants::hidden_service_ids();
		$services = array_values( array_filter( $services, static function ( $p ) use ( $hidden ) { return ! in_array( (int) $p['product_id'], $hidden, true ); } ) );
		self::$memo = array(
			'catalog'    => $catalog,
			'services'   => $services,
			'subs'       => $subs,
			'categories' => self::categories( $services ),
			'offers'     => $sections['offers'],
			'featured'   => $sections['featured'],
			'hero'       => $sections['hero'],
			'custom'     => $sections['custom'],
			'names'      => $sections['names'],
			'combos'     => $combos,
			'plans'      => (array) apply_filters( 'hvacb_storefront_plans', array() ),
			'rewards'    => Rewards::banner(),
			'reward_slides' => Rewards::slides( $catalog ),
			'hours'      => Hours::status(),
			'brand'      => Brand::get(),
			'terms'      => array(
				'service'  => TerminologyRegistry::singular( 'service' ),
				'services' => TerminologyRegistry::plural( 'service' ),
				'booking'  => TerminologyRegistry::singular( 'booking' ),
				'plans'    => TerminologyRegistry::plural( 'plan' ),
				'clients'  => TerminologyRegistry::plural( 'customer' ),
			),
		);
		return self::$memo;
	}

	/** FluentCart's own categories that hold at least one listed service, A to Z, with counts. */
	private static function categories( array $services ): array {
		$counts = array();
		foreach ( $services as $s ) {
			$counts[ $s['category_slug'] ] = ( $counts[ $s['category_slug'] ] ?? 0 ) + 1;
		}
		if ( ! $counts ) {
			return array();
		}
		$terms = get_terms( array( 'taxonomy' => BookableCatalogue::TAXONOMY, 'hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC' ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $t ) {
			if ( empty( $counts[ $t->slug ] ) ) {
				continue;
			}
			$image_id = absint( get_term_meta( $t->term_id, 'thumbnail_id', true ) );
			$image    = $image_id ? wp_get_attachment_image_url( $image_id, 'medium' ) : '';
			$out[]    = array( 'id' => (int) $t->term_id, 'name' => (string) $t->name, 'slug' => (string) $t->slug, 'image' => $image ? (string) $image : '', 'count' => (int) $counts[ $t->slug ] );
		}
		return $out;
	}
}
