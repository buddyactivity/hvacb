<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Which platform brand this installation is offered under (HVACB or Gatiy).
 *
 * One plugin serves both. The brand decides only what is platform-owned: the logo at the top of the back-office
 * sidebar, the browser icon, and the icons of the installed team and customer apps. The business's own name, logo and
 * colours (Business profile, Storefront) are never touched.
 *
 * The choice is the option hvacb_platform_brand, set on HVACB > Platform brand (administrators, technical view).
 * Defining HVACB_PLATFORM_BRAND in wp-config.php overrides the option and locks the screen.
 * Adding a brand later means one entry in brands() and one folder of images in assets/images/brands/<key>/.
 */
final class PlatformBrand {
	const OPTION      = 'hvacb_platform_brand';
	const DEFAULT_KEY = 'hvacb';

	/** @return array<string,array{name:string,logo:string}> logo = the white back-office logo file inside the brand's image folder */
	public static function brands(): array {
		return array(
			'hvacb' => array( 'name' => 'HVACB', 'logo' => 'admin-logo-white.png' ),
			'gatiy' => array( 'name' => 'Gatiy', 'logo' => 'admin-logo-white.svg' ),
		);
	}

	public static function register(): void {
		add_filter( 'hvacb_admin_mark', array( __CLASS__, 'admin_mark' ) );
		add_action( 'admin_head', array( __CLASS__, 'favicon' ), 1 );
		add_action( 'login_head', array( __CLASS__, 'favicon' ), 1 );
	}

	/** True when wp-config.php fixes the brand, so the screen cannot change it. */
	public static function locked(): bool {
		return defined( 'HVACB_PLATFORM_BRAND' ) && isset( self::brands()[ (string) HVACB_PLATFORM_BRAND ] );
	}

	public static function key(): string {
		if ( self::locked() ) {
			return (string) HVACB_PLATFORM_BRAND;
		}
		$value = sanitize_key( (string) get_option( self::OPTION, self::DEFAULT_KEY ) );
		return isset( self::brands()[ $value ] ) ? $value : self::DEFAULT_KEY;
	}

	public static function name( ?string $key = null ): string {
		$key = $key ?? self::key();
		return self::brands()[ $key ]['name'] ?? self::brands()[ self::DEFAULT_KEY ]['name'];
	}

	/** Store the choice. False when it is not a known brand or wp-config fixes it. */
	public static function save( string $key ): bool {
		if ( self::locked() || ! isset( self::brands()[ $key ] ) ) {
			return false;
		}
		update_option( self::OPTION, $key, false );
		return true;
	}

	/** Address of one image of a brand (the current brand when $key is null). The file time keeps phones from showing a stale copy. */
	public static function image( string $file, ?string $key = null ): string {
		$key  = $key ?? self::key();
		$rel  = 'assets/images/brands/' . $key . '/' . $file;
		$path = HVACB_PATH . $rel;
		return HVACB_URL . $rel . '?v=' . ( file_exists( $path ) ? (string) filemtime( $path ) : HVACB_VERSION );
	}

	/** The white logo for the back-office sidebar. */
	public static function logo( ?string $key = null ): string {
		$key = $key ?? self::key();
		return self::image( self::brands()[ $key ]['logo'] ?? 'admin-logo-white.png', $key );
	}

	/** Top of the back-office sidebar (read by Admin\Shell through its hvacb_admin_mark filter). */
	public static function admin_mark( $mark ) {
		return array( 'url' => self::logo() );
	}

	/** Browser tab icon on back-office and sign-in pages, unless the site has its own Site Icon or the administrator chose the technical view. */
	public static function favicon(): void {
		if ( function_exists( 'has_site_icon' ) && has_site_icon() ) {
			return;
		}
		if ( is_admin() && class_exists( '\HVACB\Admin\Shell' ) && ! \HVACB\Admin\Shell::business_view() ) {
			return;
		}
		echo '<link rel="icon" type="image/png" sizes="32x32" href="' . esc_url( self::image( 'favicon-32.png' ) ) . '">';
		echo '<link rel="icon" type="image/png" sizes="64x64" href="' . esc_url( self::image( 'favicon-64.png' ) ) . '">';
	}
}
