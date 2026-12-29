<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * The site's own VAPID key pair for Web Push. Created automatically the first
 * time phone alerts are switched on, so nobody edits wp-config.php. The key only
 * identifies this site to the browsers' push services; it protects no customer data.
 */
final class PushKeys {
	const OPTION = 'hvacb_vapid_keys';

	/** @return array{private:string,public:string}|null raw 32-byte secret and raw 65-byte public point */
	public static function pair(): ?array {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$private = PushCrypto::b64u_decode( (string) ( $stored['private'] ?? '' ) );
		$public  = PushCrypto::b64u_decode( (string) ( $stored['public'] ?? '' ) );
		return 32 === strlen( $private ) && 65 === strlen( $public ) && "\x04" === $public[0]
			? array( 'private' => $private, 'public' => $public )
			: null;
	}

	/** The existing pair, or a new one saved now. Null only when this server cannot make EC keys. */
	public static function ensure(): ?array {
		$existing = self::pair();
		if ( $existing ) {
			return $existing;
		}
		if ( ! extension_loaded( 'openssl' ) ) {
			return null;
		}
		$fresh = PushCrypto::generate_keypair();
		if ( ! $fresh ) {
			return null;
		}
		// add_option never overwrites: if two requests race, the first pair wins and both read it back.
		add_option( self::OPTION, array(
			'private'    => PushCrypto::b64u_encode( $fresh['private'] ),
			'public'     => PushCrypto::b64u_encode( $fresh['public'] ),
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		), '', false );
		return self::pair();
	}

	/** The public half in the form browsers expect, or '' when there is none yet. */
	public static function public_key(): string {
		$pair = self::pair();
		return $pair ? PushCrypto::b64u_encode( $pair['public'] ) : '';
	}
}
