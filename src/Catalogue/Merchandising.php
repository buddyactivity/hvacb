<?php
namespace HVACB\Catalogue;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: which products the owner shows in which Home section, and in what order.
 * Two built-in sections (Today's Special, Featured) and up to 20 owner-named ones.
 * A section is just an ordered list of FluentCart product ids; it never changes the
 * product, its price or its stock. Combos are not a section: they are the products
 * that are native FluentCart bundles.
 */
final class Merchandising {
	const MAX_CUSTOM  = 20;
	const MAX_IDS     = 100;
	const MAX_NAME    = 90;
	const BUILT_IN    = array( 'offers', 'featured' );

	public static function defaults() {
		return array(
			'sections' => array(
				'offers'   => array( 'key' => 'offers', 'type' => 'offers', 'name' => "Today's Special", 'active' => 1, 'ids' => array() ),
				'featured' => array( 'key' => 'featured', 'type' => 'featured', 'name' => 'Featured Products', 'active' => 1, 'ids' => array() ),
			),
			'hero' => 0, // Best Seller shown large in Featured; 0 = the first featured product
		);
	}

	public static function clean_name( $name ) {
		$name = trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $name ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::MAX_NAME ) : substr( $name, 0, self::MAX_NAME );
	}

	private static function clean_ids( $raw, callable $is_product ) {
		$out = array();
		foreach ( (array) $raw as $v ) {
			if ( is_bool( $v ) || is_array( $v ) || ( ! is_int( $v ) && ! ctype_digit( (string) $v ) ) ) {
				continue;
			}
			$id = (int) $v;
			if ( $id > 0 && ! in_array( $id, $out, true ) && $is_product( $id ) ) {
				$out[] = $id;
			}
			if ( count( $out ) >= self::MAX_IDS ) {
				break;
			}
		}
		return $out;
	}

	/** Clean a saved or posted state. Built-in sections always exist; unknown product ids are dropped. */
	public static function sanitize( $raw, callable $is_product ) {
		$out = self::defaults();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		$sections = isset( $raw['sections'] ) && is_array( $raw['sections'] ) ? $raw['sections'] : array();
		$custom   = 0;
		foreach ( $sections as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key = strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $key ) );
			if ( '' === $key ) {
				continue;
			}
			$built_in = in_array( $key, self::BUILT_IN, true );
			if ( ! $built_in ) {
				if ( ! preg_match( '/^[a-z][a-z0-9_-]{1,59}$/', $key ) || $custom >= self::MAX_CUSTOM ) {
					continue;
				}
				++$custom;
			}
			$name = self::clean_name( $row['name'] ?? '' );
			$out['sections'][ $key ] = array(
				'key'    => $key,
				'type'   => $built_in ? $key : 'custom',
				'name'   => '' !== $name ? $name : $out['sections'][ $key ]['name'] ?? $key,
				'active' => empty( $row['active'] ) ? 0 : 1,
				'ids'    => self::clean_ids( $row['ids'] ?? array(), $is_product ),
			);
		}
		$hero = (int) ( $raw['hero'] ?? 0 );
		$out['hero'] = ( $hero > 0 && $is_product( $hero ) ) ? $hero : 0;
		return $out;
	}

	/** Add an owner-named section. Returns the new state and its key, or null when the name or the limit refuses it. */
	public static function add_custom( array $state, $name ) {
		$name = self::clean_name( $name );
		if ( '' === $name ) {
			return null;
		}
		$count = 0;
		foreach ( $state['sections'] as $s ) {
			if ( 'custom' === $s['type'] ) {
				++$count;
			}
		}
		if ( $count >= self::MAX_CUSTOM ) {
			return null;
		}
		$slug = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $name ) ), '-' );
		$slug = substr( ( '' === $slug || ! ctype_alpha( $slug[0] ) ) ? 's-' . $slug : $slug, 0, 50 );
		$key  = $slug;
		for ( $i = 2; isset( $state['sections'][ $key ] ) || in_array( $key, self::BUILT_IN, true ); $i++ ) {
			$key = $slug . '-' . $i;
		}
		$state['sections'][ $key ] = array( 'key' => $key, 'type' => 'custom', 'name' => $name, 'active' => 1, 'ids' => array() );
		return array( $state, $key );
	}

	/** Custom sections can be removed; the two built-in ones cannot. */
	public static function remove_custom( array $state, $key ) {
		if ( isset( $state['sections'][ $key ] ) && 'custom' === $state['sections'][ $key ]['type'] ) {
			unset( $state['sections'][ $key ] );
		}
		return $state;
	}


	/** Section keys that currently list this product. */
	public static function placements( array $state, $product_id ) {
		$keys = array();
		foreach ( $state['sections'] as $key => $s ) {
			if ( in_array( (int) $product_id, $s['ids'], true ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/** Put the product in exactly the given sections (it keeps its place where it already was, joins at the end elsewhere). */
	public static function place_product( array $state, $product_id, array $keys ) {
		$product_id = (int) $product_id;
		foreach ( $state['sections'] as $key => $s ) {
			$has  = in_array( $product_id, $s['ids'], true );
			$want = in_array( $key, $keys, true );
			if ( $want && ! $has && count( $s['ids'] ) < self::MAX_IDS ) {
				$state['sections'][ $key ]['ids'][] = $product_id;
			} elseif ( ! $want && $has ) {
				$state['sections'][ $key ]['ids'] = array_values( array_diff( $s['ids'], array( $product_id ) ) );
			}
		}
		if ( ! in_array( 'featured', $keys, true ) && (int) $state['hero'] === $product_id ) {
			$state['hero'] = 0;
		}
		return $state;
	}

	/**
	 * What the Home page shows. Only active sections that still have a product on sale appear.
	 *
	 * @param array $products_by_id product_id => storefront product row
	 * @return array{offers:array,featured:array,hero:?array,custom:array}
	 */
	public static function build( array $state, array $products_by_id ) {
		$pick = static function ( array $section, array $by_id ) {
			$out = array();
			foreach ( $section['ids'] as $id ) {
				if ( isset( $by_id[ $id ] ) ) {
					$out[] = $by_id[ $id ];
				}
			}
			return $out;
		};
		$result = array( 'offers' => array(), 'featured' => array(), 'hero' => null, 'custom' => array(), 'names' => array() );
		foreach ( $state['sections'] as $key => $s ) {
			$result['names'][ $key ] = $s['name'];
			if ( empty( $s['active'] ) ) {
				continue;
			}
			$items = $pick( $s, $products_by_id );
			if ( ! $items ) {
				continue;
			}
			if ( 'offers' === $key ) {
				$result['offers'] = $items;
			} elseif ( 'featured' === $key ) {
				$result['featured'] = $items;
			} else {
				$result['custom'][] = array( 'key' => $key, 'name' => $s['name'], 'products' => $items );
			}
		}
		$result['hero'] = self::hero( $result['featured'], (int) $state['hero'] );
		return $result;
	}

	/** The large Featured card: the owner's Best Seller pick if it is featured, otherwise the first featured product. */
	public static function hero( array $featured, $pick ) {
		if ( ! $featured ) {
			return null;
		}
		if ( $pick > 0 ) {
			foreach ( $featured as $p ) {
				if ( (int) $p['product_id'] === (int) $pick ) {
					return $p;
				}
			}
		}
		return $featured[0];
	}
}
