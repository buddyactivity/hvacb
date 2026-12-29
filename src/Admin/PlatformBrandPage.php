<?php
namespace HVACB\Admin;

use HVACB\Core\PlatformBrand;

defined( 'ABSPATH' ) || exit;

/**
 * HVACB > Platform brand: which brand (HVACB or Gatiy) this installation is offered under.
 * Administrators only. The business view leaves it out of the sidebar, so it shows in the technical view only.
 */
final class PlatformBrandPage {
	const PAGE  = 'hvacb-platform';
	const CAP   = 'manage_options';
	const NONCE = 'hvacb_platform_brand';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 22 );
		add_action( 'admin_post_hvacb_platform_brand_save', array( __CLASS__, 'save' ) );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Platform brand', 'hvacb' ), __( 'Platform brand', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function save(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$key  = isset( $_POST['brand'] ) ? sanitize_key( wp_unslash( $_POST['brand'] ) ) : '';
		$flag = PlatformBrand::save( $key ) ? 'saved' : 'failed';
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, $flag => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$current = PlatformBrand::key();
		$locked  = PlatformBrand::locked();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notices
		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'Platform brand', 'hvacb' ) . '</h1></div>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Platform brand saved.', 'hvacb' ) . '</p></div>';
		}
		if ( isset( $_GET['failed'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The brand could not be changed.', 'hvacb' ) . '</p></div>';
		}
		// phpcs:enable
		echo '<p class="hvacb-sub">' . esc_html__( 'Which brand this installation is offered under. It changes the logo at the top of the back office, the browser icon, and the icons of the installed team and customer apps. The business\'s own name, logo and colours are not affected.', 'hvacb' ) . '</p>';
		if ( $locked ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The brand is fixed in wp-config.php (HVACB_PLATFORM_BRAND). Remove that line to change it here.', 'hvacb' ) . '</p></div>';
		}
		echo '<div class="hvacb-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_platform_brand_save">';
		wp_nonce_field( self::NONCE );
		echo '<div style="display:flex;flex-wrap:wrap;gap:16px;margin-bottom:16px">';
		foreach ( PlatformBrand::brands() as $key => $brand ) {
			echo '<label style="display:block;min-width:240px;flex:1 1 240px;border:2px solid ' . ( $key === $current ? '#2563eb' : '#d0d7de' ) . ';border-radius:12px;padding:16px;cursor:' . ( $locked ? 'default' : 'pointer' ) . '">';
			echo '<input type="radio" name="brand" value="' . esc_attr( $key ) . '"' . checked( $key, $current, false ) . disabled( $locked, true, false ) . '> <strong>' . esc_html( $brand['name'] ) . '</strong>';
			echo '<div style="display:flex;align-items:center;gap:14px;margin-top:12px">';
			echo '<span style="background:#103b55;border-radius:8px;padding:10px 14px;display:inline-block"><img src="' . esc_url( PlatformBrand::logo( $key ) ) . '" alt="" style="height:26px;width:auto;display:block"></span>';
			echo '<img src="' . esc_url( PlatformBrand::image( 'pwa-192.png', $key ) ) . '" alt="" width="56" height="56" style="border-radius:12px;border:1px solid #d0d7de">';
			echo '</div></label>';
		}
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Phones that already installed the app keep the old icon: Android refreshes it by itself; on iPhone remove the app and add it to the Home Screen again.', 'hvacb' ) . '</p>';
		if ( ! $locked ) {
			echo '<p><button class="button button-primary">' . esc_html__( 'Save platform brand', 'hvacb' ) . '</button></p>';
		}
		echo '</form></div></div>';
	}
}
