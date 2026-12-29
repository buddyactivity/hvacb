<?php
/**
 * Creates and verifies the schema. Runs on activation, and again from Plugin::boot() only when the stored
 * schema version differs from the code, so a normal request pays for one cached option read.
 *
 * @package HVACB
 */

namespace HVACB\Database;

defined( 'ABSPATH' ) || exit;

final class Installer {

	const OPTION = 'hvacb_schema_version';

	/** Cheap request-time check. */
	public static function maybe_install(): void {
		if ( (int) get_option( self::OPTION, 0 ) !== Schema::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		foreach ( Schema::tables() as $suffix => $definition ) {
			dbDelta( 'CREATE TABLE ' . self::table( $suffix ) . " (\n" . $definition . "\n) ENGINE=InnoDB {$collate};" );
		}

		$missing = self::missing_tables();
		if ( array() !== $missing ) {
			// Leave the version unset so the next request retries, and say what failed.
			update_option( 'hvacb_install_error', 'Missing tables: ' . implode( ', ', $missing ), false );
			return;
		}

		delete_option( 'hvacb_install_error' );
		self::seed_business();
		update_option( self::OPTION, Schema::VERSION, true );
	}

	public static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_' . $suffix;
	}

	/** @return string[] Suffixes of tables that do not exist. */
	public static function missing_tables(): array {
		global $wpdb;
		$missing = array();
		foreach ( array_keys( Schema::tables() ) as $suffix ) {
			$table = self::table( $suffix );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$missing[] = $suffix;
			}
		}
		return $missing;
	}

	/** Exactly one business identity on a new site. */
	private static function seed_business(): void {
		global $wpdb;
		$table = self::table( 'businesses' );
		$id    = (int) $wpdb->get_var( "SELECT id FROM {$table} ORDER BY id ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $id ) {
			$name = sanitize_text_field( get_bloginfo( 'name' ) );
			$name = '' !== $name ? $name : 'Business';
			$now  = current_time( 'mysql', true );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'business_type' => 'generic',
					'name'          => $name,
					'slug'          => sanitize_title( $name ) ? sanitize_title( $name ) : 'business',
					'status'        => 'active',
					'owner_user_id' => get_current_user_id() ? get_current_user_id() : null,
					'timezone'      => wp_timezone_string(),
					'currency'      => \HVACB\Core\BusinessContext::store_currency(),
					'created_at'    => $now,
					'updated_at'    => $now,
				)
			);
			$id = (int) $wpdb->insert_id;
		}
		if ( $id ) {
			update_option( 'hvacb_business_id', $id, true );
		}
	}
}
