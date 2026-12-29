<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || exit;

/** The one reader and writer of the storefront option (`hvacb_storefront`). Cleaning lives in SettingsRules. */
final class Settings {
	const OPTION = 'hvacb_storefront';
	private static $memo = null;

	public static function all(): array {
		if ( null === self::$memo ) {
			self::$memo = SettingsRules::merge( get_option( self::OPTION, array() ) );
		}
		return self::$memo;
	}

	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/** Effective colours: the palette with any fine-tuned colours on top. */
	public static function colors(): array {
		$all = self::all();
		return array_merge( Palettes::colors( $all['palette'] ), $all['overrides'] );
	}

	public static function section_enabled( $key ): bool {
		return ! empty( self::all()['sections'][ $key ] );
	}

	public static function save( array $in ): array {
		$clean = SettingsRules::sanitize( $in, self::all() );
		update_option( self::OPTION, $clean, false );
		self::$memo = null;
		return self::all();
	}

	/** Back to the chosen palette's own colours. */
	public static function reset_colors(): void {
		$all = self::all();
		$all['overrides'] = array();
		update_option( self::OPTION, $all, false );
		self::$memo = null;
	}

	/** Permalink of one of the storefront's own pages, or ''. */
	public static function page_url( $key ): string {
		$id = (int) ( self::all()['page_ids'][ $key ] ?? 0 );
		$u  = $id ? get_permalink( $id ) : '';
		return $u ? (string) $u : '';
	}

	/** This business's referral code, made once and kept. Shown in the admin so the owner can quote it. */
	public static function referral_code(): string {
		$code = (string) get_option( 'hvacb_referral_code', '' );
		if ( '' === $code ) {
			$code = PlatformLink::code( home_url() . '|' . wp_generate_password( 12, false ) );
			update_option( 'hvacb_referral_code', $code, false );
		}
		return $code;
	}

	/** The More-menu link to HVACB, or '' when the owner has switched it off. Filterable for white-label installs. */
	public static function platform_link(): string {
		$all = self::all();
		if ( empty( $all['platform_show'] ) ) {
			return '';
		}
		$base = (string) apply_filters( 'hvacb_platform_url', $all['platform_url'] );
		if ( '' === $base && false === apply_filters( 'hvacb_platform_default_enabled', true ) ) {
			return '';
		}
		return PlatformLink::build( $base, (string) wp_parse_url( home_url(), PHP_URL_HOST ), self::referral_code() );
	}
}
