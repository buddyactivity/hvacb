<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || exit;

/**
 * The campaign awards table (one row per scratch card or instant award, so every prize has one audit trail).
 * Created on first use. card_key is unique per campaign and source, so one event can only ever give one award.
 */
final class ScratchSchema {
	const VERSION = '3';
	const OPTION  = 'hvacb_scratch_schema';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_scratch_cards';
	}

	public static function ensure(): void {
		if ( self::VERSION === get_option( self::OPTION ) ) { return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			business_id bigint(20) unsigned NOT NULL DEFAULT 1,
			card_key varchar(96) NOT NULL,
			campaign_id varchar(32) NOT NULL DEFAULT '',
			campaign_name varchar(191) NOT NULL DEFAULT '',
			delivery varchar(10) NOT NULL DEFAULT 'card',
			source_type varchar(20) NOT NULL DEFAULT 'booking',
			source_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			booking_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'issued',
			prize_type varchar(20) NOT NULL DEFAULT 'points',
			prize_points int(11) NOT NULL DEFAULT 0,
			prize_reward varchar(64) NOT NULL DEFAULT '',
			prize_label varchar(191) NOT NULL DEFAULT '',
			prize_snapshot longtext NULL,
			result_ref varchar(64) NOT NULL DEFAULT '',
			issued_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			revealed_at datetime NULL DEFAULT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY card_key (card_key),
			KEY wp_user_id (wp_user_id),
			KEY booking_id (booking_id),
			KEY campaign (campaign_id,wp_user_id),
			KEY status (status)
		) {$charset};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table && $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'prize_snapshot'" ) ) {
			update_option( self::OPTION, self::VERSION, false );
		}
	}
}
