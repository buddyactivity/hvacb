<?php
namespace HVACB\Admin;

use HVACB\Team\TeamStore;

defined( 'ABSPATH' ) || exit;

/** HVACB > My hours: a team member's own weekly hours and time off. Shown only to a signed-in team member, and only while the owner allows it. */
final class MyHoursPage {
	const PAGE = 'hvacb-my-hours';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
	}

	/** The signed-in person's team record, or null. */
	private static function member(): ?array {
		$m = TeamStore::for_user( get_current_user_id() );
		return $m && 'active' === $m['status'] ? $m : null;
	}

	public static function add_menu(): void {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) || ! TeamPage::self_service() || ! self::member() ) {
			return;
		}
		add_submenu_page( Menu::SLUG, __( 'My hours', 'hvacb' ), __( 'My hours', 'hvacb' ), 'hvacb_manage_bookings', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function render(): void {
		$m = self::member();
		if ( ! $m || ! TeamPage::self_service() || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'My hours', 'hvacb' ) . '</h1></div>';
		echo '<p class="hvacb-sub">' . esc_html__( 'The days and times customers can book you. Changes apply to new bookings straight away; bookings already made are not moved.', 'hvacb' ) . '</p>';
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>';
		}
		if ( ! empty( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( wp_unslash( rawurldecode( (string) $_GET['error'] ) ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		TeamPage::hours_cards( $m, true );
		echo '</div>';
	}
}
