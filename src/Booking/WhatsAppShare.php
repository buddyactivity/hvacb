<?php
/**
 * "Send your booking on WhatsApp": back-end switch, number and message template.
 * The site cannot confirm the customer pressed Send in WhatsApp; it only opens the chat
 * with the message filled in.
 *
 * @package HVACB
 */

namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class WhatsAppShare {

	public const OPTION = 'hvacb_whatsapp';

	/** Tokens a template may use. */
	public const TOKENS = array( 'business', 'name', 'reference', 'services', 'when', 'staff', 'where', 'total', 'payment' );

	public static function default_template(): string {
		return "Hi {business}, I have made a booking.\n"
			. "Service: {services}\n"
			. "When: {when}\n"
			. "With: {staff}\n"
			. "Where: {where}\n"
			. "Name: {name}\n"
			. "Total: {total}\n"
			. "Payment: {payment}\n"
			. "Reference: {reference}";
	}

	/** Digits only; valid when 8 to 15 digits, otherwise ''. */
	public static function digits( string $raw ): string {
		$d = preg_replace( '/\D+/', '', $raw );
		$d = is_string( $d ) ? $d : '';
		return ( strlen( $d ) >= 8 && strlen( $d ) <= 15 ) ? $d : '';
	}

	/**
	 * Fill the template. A line whose tokens are all empty is dropped, so a missing
	 * technician or address never leaves "With: " on its own.
	 *
	 * @param array<string,string> $vars
	 */
	public static function render( string $template, array $vars ): string {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $template ) as $line ) {
			$n = preg_match_all( '/\{([a-z_]+)\}/', $line, $m );
			if ( $n ) {
				$any = false;
				foreach ( $m[1] as $tok ) {
					if ( isset( $vars[ $tok ] ) && '' !== trim( (string) $vars[ $tok ] ) ) {
						$any = true;
						break;
					}
				}
				if ( ! $any ) {
					continue;
				}
				$line = preg_replace_callback(
					'/\{([a-z_]+)\}/',
					static function ( $mm ) use ( $vars ) {
						return isset( $vars[ $mm[1] ] ) ? trim( (string) $vars[ $mm[1] ] ) : '';
					},
					$line
				);
			}
			$out[] = rtrim( (string) $line );
		}
		return trim( implode( "\n", $out ) );
	}

	public static function link( string $digits, string $message ): string {
		if ( '' === $digits ) {
			return '';
		}
		return 'https://wa.me/' . $digits . '?text=' . rawurlencode( $message );
	}

	/** Clean posted settings. */
	public static function clean( array $in ): array {
		$tpl = isset( $in['whatsapp_template'] ) ? (string) $in['whatsapp_template'] : '';
		$tpl = trim( str_replace( "\r\n", "\n", $tpl ) );
		return array(
			'enabled'  => empty( $in['whatsapp_on'] ) ? 0 : 1,
			'number'   => isset( $in['whatsapp_number'] ) ? self::digits( (string) $in['whatsapp_number'] ) : '',
			'template' => substr( $tpl, 0, 1500 ),
		);
	}

	/* ---- WordPress-aware helpers (not used by unit tests) ---- */

	public static function settings(): array {
		$s = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$s = is_array( $s ) ? $s : array();
		return $s + array( 'enabled' => 0, 'number' => '', 'template' => '' );
	}

	public static function storefront_number(): string {
		if ( class_exists( '\HVACB\Storefront\Settings' ) ) {
			$p = \HVACB\Storefront\Settings::get( 'profile' );
			if ( is_array( $p ) && ! empty( $p['whatsapp'] ) ) {
				return self::digits( (string) $p['whatsapp'] );
			}
		}
		return '';
	}

	/** Own number if set, otherwise the storefront contact WhatsApp number. */
	public static function number(): string {
		$s = self::settings();
		$n = self::digits( (string) $s['number'] );
		return '' !== $n ? $n : self::storefront_number();
	}

	/** On only when switched on AND a usable number exists. */
	public static function enabled(): bool {
		$s = self::settings();
		return ! empty( $s['enabled'] ) && '' !== self::number();
	}

	public static function template(): string {
		$t = trim( (string) self::settings()['template'] );
		return '' !== $t ? $t : self::default_template();
	}

	public static function save_from_post( array $post ): void {
		update_option( self::OPTION, self::clean( $post ), false );
	}

	public static function business_name(): string {
		if ( class_exists( '\HVACB\Storefront\Brand' ) ) {
			$b = \HVACB\Storefront\Brand::get();
			if ( is_array( $b ) && ! empty( $b['name'] ) ) {
				return (string) $b['name'];
			}
		}
		return function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
	}

	/** Config handed to the booking sheet. */
	public static function client_config(): array {
		$on = self::enabled();
		return array(
			'enabled'  => $on,
			'number'   => $on ? self::number() : '',
			'template' => $on ? self::template() : '',
			'business' => self::business_name(),
		);
	}
}
