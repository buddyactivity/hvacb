<?php
namespace HVACB\Catalogue;

defined( 'ABSPATH' ) || exit;

/** Reads and writes the Home sections (option `hvacb_storefront_sections`, not autoloaded). Cleaning lives in Merchandising. */
final class MerchandisingStore {
	const OPTION = 'hvacb_storefront_sections';
	private static $memo = null;

	private static function is_product(): callable {
		return static function ( $id ) { return 'fluent-products' === get_post_type( (int) $id ); };
	}

	public static function get(): array {
		if ( null === self::$memo ) {
			self::$memo = Merchandising::sanitize( get_option( self::OPTION, array() ), self::is_product() );
		}
		return self::$memo;
	}

	public static function save( array $state ): array {
		update_option( self::OPTION, Merchandising::sanitize( $state, self::is_product() ), false );
		self::$memo = null;
		return self::get();
	}

	/** Put one product in exactly these sections (from the product screen). */
	public static function place_product( int $product_id, array $keys ): void {
		self::save( Merchandising::place_product( self::get(), $product_id, $keys ) );
	}

}
