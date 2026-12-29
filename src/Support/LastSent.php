<?php
namespace HVACB\Support;

defined( 'ABSPATH' ) || exit;

/** When each kind of email last went out, so the owner can see what is working. One small option. */
final class LastSent {
	const OPTION = 'hvacb_email_last_sent';

	public static function mark( string $key ): void {
		$all         = self::all();
		$all[ $key ] = time();
		update_option( self::OPTION, $all, false );
	}

	/** @return array<string,int> */
	public static function all(): array {
		$a = get_option( self::OPTION, array() );
		return is_array( $a ) ? array_map( 'intval', $a ) : array();
	}
}
