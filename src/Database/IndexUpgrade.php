<?php
/**
 * Adds the indexes the background sweeps need to existing installations.
 *
 * Schema::tables() carries the canonical definition, which covers a fresh install. dbDelta is
 * unreliable at adding a new KEY to a table that already exists, so an upgrade path that only
 * bumped the schema version could leave an existing site without these indexes and with no
 * signal that anything was missing. This checks and adds them directly, the same pattern
 * PaymentSchema and TeamSchema already use for added columns.
 *
 * Measured on the development site with 50,000 bookings before these indexes existed: the
 * five-minute order sweep examined every row in order_links (49,984) and sorted the result,
 * taking 24 ms; the completed-order sweep took 30 ms the same way. Both run every five
 * minutes forever, so on shared hosting this was steady background load that grew with the
 * table.
 *
 * Steady-state cost of this class: one autoloaded option read.
 *
 * @package HVACB
 */

namespace HVACB\Database;

defined( 'ABSPATH' ) || exit;

final class IndexUpgrade {

	const VERSION = 1;
	const OPTION  = 'hvacb_index_upgrade';

	/**
	 * Indexes to guarantee, as table suffix => index name => column list.
	 *
	 * @return array<string,array<string,string>>
	 */
	private static function wanted(): array {
		return array(
			'order_links' => array(
				// OrderReactions::sweep filters on state and cancel_done, then orders by updated_at.
				'link_sweep'      => 'state,cancel_done,updated_at',
				// BookingOrderCompletion::sweep drives its join from role plus state.
				'link_role_state' => 'role,state',
			),
		);
	}

	public static function ensure(): void {
		if ( (int) get_option( self::OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		global $wpdb;
		$all_present = true;
		foreach ( self::wanted() as $suffix => $indexes ) {
			$table = $wpdb->prefix . 'hvacb_' . $suffix;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB
				return; // the installer has not built the tables yet; try again next request
			}
			foreach ( $indexes as $name => $columns ) {
				if ( self::has_index( $table, $name ) ) {
					continue;
				}
				// Index names and columns are literals from wanted(), never caller input.
				$wpdb->query( "ALTER TABLE {$table} ADD KEY {$name} ({$columns})" ); // phpcs:ignore WordPress.DB
				if ( ! self::has_index( $table, $name ) ) {
					$all_present = false;
				}
			}
		}
		if ( $all_present ) {
			update_option( self::OPTION, self::VERSION, true );
		}
	}

	private static function has_index( string $table, string $name ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $name ) ); // phpcs:ignore WordPress.DB
	}
}
