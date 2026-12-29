<?php
namespace HVACB\Admin;

use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings as StorefrontSettings;

defined( 'ABSPATH' ) || exit;

/** The WordPress sign-in and password-reset pages, dressed as the business's own. Authentication itself is untouched. */
final class LoginBranding {
	public static function register(): void {
		add_filter( 'login_headerurl', static function () { return home_url( '/' ); } );
		add_filter( 'login_headertext', static function () { return Brand::get()['name']; } );
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'style' ) );
	}

	public static function style(): void {
		$t     = AdminTheme::tokens( StorefrontSettings::colors() );
		$brand = Brand::get();
		$logo  = $brand['logo'] ? 'background-image:url("' . esc_url_raw( $brand['logo'] ) . '");' : 'background-image:none;text-indent:0;font-size:22px;font-weight:700;line-height:1.3;width:auto;height:auto;color:' . $t['nav'] . ';';
		echo '<style id="hvacb-login">body.login{background:#f6f7f9}body.login #login{width:min(360px,90vw)}body.login #loginform,body.login #lostpasswordform,body.login #resetpassform{border:1px solid #e5e7eb;border-radius:16px;box-shadow:0 10px 32px rgba(15,23,42,.08)}body.login .button-primary{background:' . esc_attr( $t['accent'] ) . ';border-color:' . esc_attr( $t['accent'] ) . ';color:' . esc_attr( $t['on_accent'] ) . ';box-shadow:none}body.login #login h1 a{' . $logo . 'background-size:contain;background-position:center;background-repeat:no-repeat;height:84px;width:100%}body.login #backtoblog,body.login #nav{text-align:center}</style>';
	}
}
