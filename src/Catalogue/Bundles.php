<?php
namespace HVACB\Catalogue;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * A combo is a native FluentCart bundle variation (children listed in the
 * variation's other_info.bundle_child_ids). FluentCart is the only writer;
 * this class reads and checks. The booking keeps a snapshot of the children
 * so the order can be checked against it later.
 */
final class Bundles {
	const MAX_CHILDREN = 10;

	/** Pure: positive, unique integer ids, order kept. */
	public static function sanitize_ids( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $v ) {
			if ( is_bool( $v ) || is_array( $v ) || ( ! is_int( $v ) && ! ctype_digit( (string) $v ) ) ) {
				continue;
			}
			$id = (int) $v;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Pure rule check. $facts: child id => exists, active, one_time, published, bookable, is_bundle, product_id, estimate.
	 * @return string[] problems; empty means valid
	 */
	public static function problems( $parent_product_id, array $ids, array $facts ) {
		$errors = array();
		if ( ! $ids ) {
			$errors[] = 'A bundle needs at least one item.';
		}
		if ( count( $ids ) > self::MAX_CHILDREN ) {
			$errors[] = sprintf( 'A bundle can contain at most %d items.', self::MAX_CHILDREN );
		}
		foreach ( $ids as $id ) {
			$f = $facts[ $id ] ?? null;
			if ( ! $f || empty( $f['exists'] ) ) {
				$errors[] = sprintf( 'Item #%d does not exist.', $id );
				continue;
			}
			if ( (int) $f['product_id'] === (int) $parent_product_id ) {
				$errors[] = sprintf( 'Item #%d belongs to the bundle product itself.', $id );
			}
			if ( ! empty( $f['is_bundle'] ) ) {
				$errors[] = sprintf( 'Item #%d is a bundle; bundles cannot be nested.', $id );
			}
			if ( empty( $f['active'] ) || empty( $f['published'] ) ) {
				$errors[] = sprintf( 'Item #%d is not active and published.', $id );
			}
			if ( empty( $f['one_time'] ) ) {
				$errors[] = sprintf( 'Item #%d is a subscription; only one-time items are allowed.', $id );
			}
			if ( empty( $f['bookable'] ) ) {
				$errors[] = sprintf( 'Item #%d is not enabled for booking.', $id );
			}
			if ( ! empty( $f['estimate'] ) ) {
				$errors[] = sprintf( 'Item #%d uses estimate pricing; bundles need fixed-price items.', $id );
			}
		}
		return $errors;
	}


	/** Pure: the child variation ids a bundle variation lists in its other_info. */
	public static function child_ids( $other_info ) {
		return self::sanitize_ids( self::decode( $other_info )['bundle_child_ids'] ?? array() );
	}

	/** Pure: does this other_info mark a bundle product? */
	public static function flagged( $other_info ) {
		return 'yes' === ( self::decode( $other_info )['is_bundle_product'] ?? 'no' );
	}

	private static function decode( $v ) {
		if ( is_string( $v ) ) {
			$v = json_decode( $v, true );
		}
		return is_array( $v ) ? $v : array();
	}

	public static function is_bundle( $variation_id ) {
		if ( (int) $variation_id < 1 || ! class_exists( '\FluentCart\App\Models\ProductVariation' ) ) {
			return false;
		}
		$row = \FluentCart\App\Models\ProductVariation::query()->find( (int) $variation_id );
		if ( ! $row ) {
			return false;
		}
		$info = self::decode( $row->other_info );
		if ( 'yes' === ( $info['is_bundle_product'] ?? 'no' ) ) {
			return true;
		}
		$detail = class_exists( '\FluentCart\App\Models\ProductDetail' ) ? \FluentCart\App\Models\ProductDetail::query()->where( 'post_id', (int) $row->post_id )->first() : null;
		return $detail && 'yes' === ( self::decode( $detail->other_info )['is_bundle_product'] ?? 'no' );
	}

	/**
	 * The validated children of a bundle variation, as a snapshot for the booking line.
	 * @return array|\WP_Error list of {product_id, variant_id, name, unit_minor}
	 */
	public static function components( $variation_id ) {
		$unavailable = new \WP_Error( 'item_not_bookable', __( 'This combo is not available right now.', 'hvacb' ) );
		$row = \FluentCart\App\Models\ProductVariation::query()->find( (int) $variation_id );
		if ( ! $row ) {
			return $unavailable;
		}
		$ids = self::sanitize_ids( self::decode( $row->other_info )['bundle_child_ids'] ?? array() );
		$children = \FluentCart\App\Models\ProductVariation::query()->whereIn( 'id', $ids )->get();
		$facts = array();
		$out   = array();
		foreach ( $children as $c ) {
			$pid  = (int) $c->post_id;
			$cfg  = BookingConfig::get( $pid );
			$facts[ (int) $c->id ] = array(
				'exists' => true, 'active' => 'active' === (string) $c->item_status, 'one_time' => 'subscription' !== (string) $c->payment_type,
				'published' => 'publish' === get_post_status( $pid ), 'bookable' => ! empty( $cfg['enabled'] ),
				'is_bundle' => self::is_bundle( (int) $c->id ), 'product_id' => $pid,
				'estimate' => 'estimate' === BookingConfig::pricing_mode( $cfg, (int) $c->id ),
			);
			$title = trim( (string) $c->variation_title );
			$base  = (string) get_the_title( $pid );
			$out[ (int) $c->id ] = array(
				'product_id' => $pid, 'variant_id' => (int) $c->id,
				'name' => ( '' === $title || $title === $base ) ? $base : $base . ', ' . $title, 'unit_minor' => (int) $c->item_price,
			);
		}
		if ( self::problems( (int) $row->post_id, $ids, $facts ) ) {
			return $unavailable;
		}
		return array_values( array_intersect_key( $out, array_flip( $ids ) ) );
	}
}
