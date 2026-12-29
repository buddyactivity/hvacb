<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * FluentCart's order routes only accept a signed-in store administrator, but
 * a guest booking online (or a customer, or a staff member) is the one making
 * the request. For the one callback that creates the order, the request runs
 * as the store's administrator and then switches straight back, even if the
 * callback throws. Nothing is stored.
 */
final class CapabilityGrant {
	/** The administrator the order is created as: the lowest-numbered one. */
	public static function actor_id(): int {
		$ids = get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) );
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * @param callable $fn
	 * @return mixed
	 */
	public static function run( callable $fn ) {
		$actor = self::actor_id();
		$prev  = get_current_user_id();
		if ( $actor < 1 ) {
			return $fn(); // no administrator exists; FluentCart will refuse and the booking is flagged
		}
		wp_set_current_user( $actor );
		try {
			return $fn();
		} finally {
			wp_set_current_user( $prev );
		}
	}
}
