<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Whether phone alerts can work on this site. Fail-closed: every requirement is
 * checked, and reason() says which one is missing in words the page can show.
 * The owner's switch is the only setting; keys and the contact address are automatic.
 */
final class PushConfiguration {

	/** Browsers' push services want a way to reach the site owner if something misbehaves. */
	public static function subject(): string {
		$mail = (string) get_option( 'admin_email', '' );
		return is_email( $mail ) ? 'mailto:' . $mail : '';
	}

	public static function enabled(): bool {
		return ! empty( NotificationSettings::get()['push_enabled'] );
	}

	/** Why alerts cannot work right now: off | https | server | keys, or '' when they can. */
	public static function reason(): string {
		if ( ! self::enabled() ) {
			return 'off';
		}
		if ( ! is_ssl() ) {
			return 'https';
		}
		if ( ! extension_loaded( 'openssl' ) || ! function_exists( 'openssl_pkey_derive' ) || ! function_exists( 'hash_hkdf' ) || '' === self::subject() ) {
			return 'server';
		}
		return PushKeys::pair() ? '' : 'keys';
	}

	public static function ready(): bool {
		return '' === self::reason();
	}

	public static function public_key(): string {
		return self::ready() ? PushKeys::public_key() : '';
	}

	/** Creates the site's keys when alerts are on but none exist yet, then reports. */
	public static function status(): array {
		if ( self::enabled() && is_ssl() && ! PushKeys::pair() ) {
			PushKeys::ensure();
		}
		$ready = self::ready();
		return array(
			'ready'      => $ready,
			'reason'     => self::reason(),
			'enabled'    => self::enabled(),
			'https'      => is_ssl(),
			'public_key' => $ready ? PushKeys::public_key() : '',
		);
	}
}
