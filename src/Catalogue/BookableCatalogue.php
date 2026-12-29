<?php
namespace HVACB\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Reads FluentCart's published products and their active options in a handful of queries and
 * hands each one to ProductView. Read-only: FluentCart owns name, price, compare price, stock
 * and category. HVACB adds only "bookable", duration and estimate pricing (BookingConfig).
 * Model and column names (stock_status, manage_stock, available, compare_price) are
 * verified in the G2 staging run.
 */
final class BookableCatalogue {
	const POST_TYPE = 'fluent-products';
	const TAXONOMY  = 'product-categories'; // G2
	const LIMIT     = 200;

	private static $memo = null;

	/** Every listed product (bookable or not), cheapest option first. */
	public static function products(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		self::$memo = array();
		if ( ! class_exists( '\FluentCart\App\Models\ProductVariation' ) ) {
			return self::$memo;
		}
		$ids = get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'numberposts' => self::LIMIT, 'fields' => 'ids', 'orderby' => 'menu_order title', 'order' => 'ASC' ) );
		if ( ! $ids ) {
			return self::$memo;
		}
		update_postmeta_cache( $ids );
		update_object_term_cache( $ids, self::POST_TYPE );

		$rows = array();
		foreach ( \FluentCart\App\Models\ProductVariation::query()->whereIn( 'post_id', $ids )->where( 'item_status', 'active' )->get() as $r ) {
			$rows[ (int) $r->post_id ][] = $r;
		}
		$flagged = array();
		if ( class_exists( '\FluentCart\App\Models\ProductDetail' ) ) {
			foreach ( \FluentCart\App\Models\ProductDetail::query()->whereIn( 'post_id', $ids )->get() as $d ) {
				$flagged[ (int) $d->post_id ] = Bundles::flagged( $d->other_info );
			}
		}
		$children = self::children( $rows );

		foreach ( $ids as $pid ) {
			if ( empty( $rows[ $pid ] ) ) {
				continue;
			}
			$cfg    = BookingConfig::get( $pid );
			$is_bundle_product = ! empty( $flagged[ $pid ] );
			$views  = array();
			foreach ( $rows[ $pid ] as $v ) {
				$is_bundle = $is_bundle_product || Bundles::flagged( $v->other_info );
				$views[] = ProductView::variant( array(
					'id'               => (int) $v->id,
					'product_id'       => $pid,
					'title'            => html_entity_decode( (string) $v->variation_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'price_minor'      => (int) $v->item_price,
					'compare_minor'    => (int) $v->compare_price,
					'payment_type'     => (string) $v->payment_type,
					'repeat_interval'  => (string) ( $v->other_info['repeat_interval'] ?? 'yearly' ),
					'times'            => (int) ( $v->other_info['times'] ?? 0 ),
					'trial_days'       => (int) ( $v->other_info['trial_days'] ?? 0 ),
					'signup_fee'       => (int) ( $v->other_info['signup_fee'] ?? 0 ),
					'in_stock'         => self::in_stock( $v ),
					'left'             => self::left( $v ),
					'mode'             => BookingConfig::pricing_mode( $cfg, (int) $v->id ),
					'duration'         => $cfg['duration'],
					'product_bookable' => ! empty( $cfg['enabled'] ),
					'bundle'           => $is_bundle ? self::bundle( $pid, $v, $children ) : null,
				) );
			}
			$terms = get_the_terms( $pid, self::TAXONOMY );
			$term  = ( is_array( $terms ) && $terms ) ? reset( $terms ) : null;
			$view  = ProductView::product( array(
				'id'          => $pid,
				'name'        => html_entity_decode( (string) get_the_title( $pid ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'description' => wp_strip_all_tags( get_the_excerpt( $pid ) ),
				'image'       => (string) get_the_post_thumbnail_url( $pid, 'medium_large' ),
				'category'    => $term ? array( 'name' => $term->name, 'slug' => $term->slug ) : array( 'name' => __( 'Services', 'hvacb' ), 'slug' => 'services' ),
				'native_type' => $is_bundle_product || self::any_bundle( $rows[ $pid ] ) ? 'bundle' : 'simple',
			), $views );
			if ( $view ) {
				self::$memo[] = $view;
			}
		}
		return self::$memo;
	}

	/** Same products keyed by product id. */
	public static function by_id(): array {
		$out = array();
		foreach ( self::products() as $p ) {
			$out[ $p['product_id'] ] = $p;
		}
		return $out;
	}

	/** What the booking form needs: products with at least one bookable option, and only those options. */
	public static function bookable(): array {
		$out = array();
		foreach ( self::products() as $p ) {
			$opts = ProductView::bookable_variants( $p );
			if ( $opts ) {
				$p['variants'] = $opts;
				$out[] = $p;
			}
		}
		return $out;
	}

	private static function any_bundle( array $rows ): bool {
		foreach ( $rows as $v ) {
			if ( Bundles::flagged( $v->other_info ) ) {
				return true;
			}
		}
		return false;
	}

	private static function in_stock( $v ): bool {
		if ( 'out-of-stock' === (string) ( $v->stock_status ?? '' ) ) {
			return false;
		}
		return 1 !== (int) ( $v->manage_stock ?? 0 ) || (int) ( $v->available ?? 0 ) > 0;
	}

	private static function left( $v ) {
		return 1 === (int) ( $v->manage_stock ?? 0 ) ? max( 0, (int) ( $v->available ?? 0 ) ) : null;
	}

	/** Child variations of every bundle option, read in one query. @return array id => {row, product_id} */
	private static function children( array $rows ): array {
		$want = array();
		foreach ( $rows as $list ) {
			foreach ( $list as $v ) {
				foreach ( Bundles::child_ids( $v->other_info ) as $cid ) {
					$want[ $cid ] = $cid;
				}
			}
		}
		$out = array();
		if ( $want ) {
			foreach ( \FluentCart\App\Models\ProductVariation::query()->whereIn( 'id', array_values( $want ) )->get() as $c ) {
				$out[ (int) $c->id ] = $c;
			}
		}
		return $out;
	}

	/** Bundle facts for one option: valid or not, what it includes, what those cost apart, how many can still be sold. */
	private static function bundle( int $pid, $v, array $children ): array {
		$ids   = Bundles::child_ids( $v->other_info );
		$facts = array();
		$items = array();
		$worth = 0;
		$left  = null;
		foreach ( $ids as $cid ) {
			$c = $children[ $cid ] ?? null;
			if ( ! $c ) {
				continue;
			}
			$cpid  = (int) $c->post_id;
			$cfg   = BookingConfig::get( $cpid );
			$facts[ $cid ] = array(
				'exists' => true, 'active' => 'active' === (string) $c->item_status, 'one_time' => 'subscription' !== (string) $c->payment_type,
				'published' => 'publish' === get_post_status( $cpid ), 'bookable' => ! empty( $cfg['enabled'] ),
				'is_bundle' => Bundles::flagged( $c->other_info ), 'product_id' => $cpid,
				'estimate' => 'estimate' === BookingConfig::pricing_mode( $cfg, $cid ),
			);
			$title = trim( html_entity_decode( (string) $c->variation_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$base  = html_entity_decode( (string) get_the_title( $cpid ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$items[] = ( '' === $title || $title === $base ) ? $base : $base . ', ' . $title;
			$worth += (int) $c->item_price;
			$cl = self::left( $c );
			if ( null !== $cl ) {
				$left = null === $left ? $cl : min( $left, $cl );
			}
		}
		return array( 'ok' => ! Bundles::problems( $pid, $ids, $facts ), 'items' => $items, 'worth_minor' => $worth, 'left' => $left );
	}
}
