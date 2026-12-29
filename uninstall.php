<?php
/**
 * Uninstall. Data is kept unless the owner turned on "delete all data when the plugin is deleted".
 *
 * FluentCart orders, myCred points, Bit CRM records and MailerPress campaigns belong to those
 * plugins and are never touched here.
 *
 * @package HVACB
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Scheduled work is removed either way: nothing is left to run it.
$hvacb_crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
$hvacb_hooks = array();
foreach ( is_array( $hvacb_crons ) ? $hvacb_crons : array() as $hvacb_events ) {
	foreach ( array_keys( (array) $hvacb_events ) as $hvacb_hook ) {
		if ( 0 === strpos( (string) $hvacb_hook, 'hvacb_' ) ) {
			$hvacb_hooks[ (string) $hvacb_hook ] = true;
		}
	}
}
foreach ( array_keys( $hvacb_hooks ) as $hvacb_hook ) {
	wp_unschedule_hook( $hvacb_hook );
}

if ( ! get_option( 'hvacb_delete_data_on_uninstall' ) ) {
	return;
}

global $wpdb;

require_once __DIR__ . '/src/Database/Schema.php';
$hvacb_tables = array_keys( \HVACB\Database\Schema::tables() ); // one list, so it cannot drift from the installer
foreach ( $hvacb_tables as $hvacb_suffix ) {
	$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . 'hvacb_' . $hvacb_suffix ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
}

// Every option, transient and user-meta key we own shares one prefix.
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'hvacb_' ) . '%', $wpdb->esc_like( '_transient_hvacb_' ) . '%', $wpdb->esc_like( '_transient_timeout_hvacb_' ) . '%' ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'hvacb_' ) . '%' ) );
// phpcs:enable

// Roles and capabilities added by HVACB.
foreach ( array_keys( wp_roles()->roles ) as $hvacb_role_name ) {
	$hvacb_role = get_role( $hvacb_role_name );
	if ( ! $hvacb_role ) {
		continue;
	}
	if ( 0 === strpos( $hvacb_role_name, 'hvacb_' ) ) {
		remove_role( $hvacb_role_name );
		continue;
	}
	foreach ( array_keys( (array) $hvacb_role->capabilities ) as $hvacb_cap ) {
		if ( 0 === strpos( (string) $hvacb_cap, 'hvacb_' ) ) {
			$hvacb_role->remove_cap( $hvacb_cap );
		}
	}
}
wp_cache_flush();
