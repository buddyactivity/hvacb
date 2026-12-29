<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingFilters;
use HVACB\Booking\BookingListQuery;

defined( 'ABSPATH' ) || exit;

/**
 * The All Bookings list request: validated filters, the caller's scope, and list URLs that keep the filters.
 * One place, so the table, tabs, chips, totals, export and row actions all read the same state.
 */
final class BookingsRequest {
	const PER_PAGE_META = 'hvacb_bookings_per_page';

	/** @var array|null */
	private static $filters = null;

	/** Validated filters for this request. Rows per page falls back to what the user last chose. */
	public static function filters(): array {
		if ( null === self::$filters ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters, validated by BookingFilters
			$raw = wp_unslash( $_GET );
			$f   = BookingFilters::sanitize( is_array( $raw ) ? $raw : array(), current_time( 'Y-m-d' ), (int) get_option( 'start_of_week', 1 ) );
			$asked = isset( $raw['per_page'] ) ? (int) $raw['per_page'] : 0;
			$saved = (int) get_user_meta( get_current_user_id(), self::PER_PAGE_META, true );
			if ( in_array( $asked, BookingFilters::PER_PAGE_CHOICES, true ) ) {
				if ( $asked !== $saved ) { update_user_meta( get_current_user_id(), self::PER_PAGE_META, $asked );
				}
			} elseif ( in_array( $saved, BookingFilters::PER_PAGE_CHOICES, true ) ) {
				$f['per_page'] = $saved;
			}
			self::$filters = $f;
		}
		return self::$filters;
	}

	/** The permission the query applies last: array( staff_id, shared ). */
	public static function scope(): array {
		return array( 'staff_id' => Scope::staff_id(), 'shared' => Scope::shares_queue() );
	}

	public static function query(): BookingListQuery {
		return new BookingListQuery();
	}

	/** A list URL that keeps the current filters; a null or '' value drops one. Leaves out the page number. */
	public static function url( array $override = array() ): string {
		$args = array_merge( BookingFilters::to_query( self::filters() ), $override );
		return Scope::list_url( array_filter( $args, static function ( $v ) { return null !== $v && '' !== $v && 0 !== $v; } ) );
	}

	/** The same URL with the filters of $f (for tabs: another view, same filters). */
	public static function url_for_view( string $view ): string {
		return self::url( array( 'view' => 'all' === $view ? null : $view, 'paged' => null ) );
	}
}
