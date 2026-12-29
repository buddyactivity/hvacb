<?php
namespace HVACB\Integrations\BitCRM;

defined( 'ABSPATH' ) || exit;

/**
 * Who Bit CRM records as the author when HVACB writes to it with nobody signed in (the background booking sync, a guest
 * booking). Before this, those writes carried user 0, which Bit CRM shows as "Unknown". They now carry a dedicated
 * "System Automation" account: no role, no capabilities, nobody knows its password, so it cannot sign in.
 * It is used only when no one is signed in; a real person's own actions keep their own name. Records written before this
 * stay as they were.
 */
final class SystemActor {
	const OPTION = 'hvacb_system_actor_id';
	const LOGIN  = 'hvacb-system-automation';
	const NAME   = 'System Automation';

	/** The account's id, created on first use. 0 when it cannot be made (callers then carry on exactly as before). */
	public static function user_id(): int {
		$id = (int) get_option( self::OPTION, 0 );
		if ( $id > 0 && get_userdata( $id ) ) { return $id;
		}
		$existing = get_user_by( 'login', self::LOGIN );
		if ( $existing ) {
			update_option( self::OPTION, (int) $existing->ID, false );
			return (int) $existing->ID;
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$new  = wp_insert_user( array(
			'user_login'           => self::LOGIN,
			'user_pass'            => wp_generate_password( 64, true, true ),
			'user_email'           => 'system-automation@' . ( '' !== $host ? $host : 'example.invalid' ),
			'display_name'         => self::NAME,
			'nickname'             => self::NAME,
			'first_name'           => 'System',
			'last_name'            => 'Automation',
			'role'                 => '',
			'show_admin_bar_front' => 'false',
		) );
		if ( is_wp_error( $new ) ) {
			error_log( '[HVACB] System Automation user could not be created: ' . $new->get_error_message() );
			return 0;
		}
		update_option( self::OPTION, (int) $new, false );
		return (int) $new;
	}

	/** Run $fn as System Automation when nobody is signed in; otherwise run it as the person who is. */
	public static function run( callable $fn ) {
		if ( get_current_user_id() > 0 ) { return $fn();
		}
		$id = self::user_id();
		if ( $id < 1 ) { return $fn();
		}
		wp_set_current_user( $id );
		try {
			return $fn();
		} finally {
			wp_set_current_user( 0 );
		}
	}
}