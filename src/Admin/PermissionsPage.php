<?php
namespace HVACB\Admin;

use HVACB\Core\Permissions;

defined( 'ABSPATH' ) || exit;

/** HVACB > Permissions: the business owner chooses what Staff and Managers may do. */
final class PermissionsPage {
	const PAGE  = 'hvacb-permissions';
	const CAP   = 'hvacb_manage_team';
	const NONCE = 'hvacb_permissions';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 21 );
		add_action( 'admin_post_hvacb_permissions_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_hvacb_permissions_reset', array( __CLASS__, 'reset' ) );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Permissions', 'hvacb' ), __( 'Permissions', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function guard(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
	}

	private static function back( string $flag ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, $flag => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save(): void {
		self::guard();
		$in     = isset( $_POST['perm'] ) ? (array) wp_unslash( $_POST['perm'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		$matrix = array();
		foreach ( array_keys( Permissions::roles() ) as $role ) {
			$matrix[ $role ] = isset( $in[ $role ] ) ? array_map( 'sanitize_key', (array) $in[ $role ] ) : array();
		}
		Permissions::save( $matrix );
		self::back( 'saved' );
	}

	public static function reset(): void {
		self::guard();
		Permissions::reset();
		self::back( 'reset' );
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notices
		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'Permissions', 'hvacb' ) . '</h1></div>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Permissions saved.', 'hvacb' ) . '</p></div>';
		}
		if ( isset( $_GET['reset'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Permissions are back to the recommended settings.', 'hvacb' ) . '</p></div>';
		}
		// phpcs:enable
		echo '<p class="hvacb-sub">' . esc_html__( 'Choose what your Staff and Managers can do. Owners always have everything. Staff only ever see the customers and deals they own, whatever is ticked here.', 'hvacb' ) . '</p>';
		echo '<div class="hvacb-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_permissions_save">';
		wp_nonce_field( self::NONCE );
		echo '<table class="widefat striped hvacb-narrow hvacb-perm-table"><thead><tr><th>' . esc_html__( 'Permission', 'hvacb' ) . '</th>';
		foreach ( Permissions::roles() as $label ) {
			echo '<th>' . esc_html( $label ) . '</th>';
		}
		echo '<th>' . esc_html__( 'Owner', 'hvacb' ) . '</th></tr></thead><tbody>';
		foreach ( Permissions::editable() as $cap => $label ) {
			echo '<tr><td>' . esc_html( $label ) . '</td>';
			foreach ( array_keys( Permissions::roles() ) as $role ) {
				echo '<td data-label="' . esc_attr( (string) ( Permissions::roles()[ $role ] ?? $role ) ) . '"><input type="checkbox" name="perm[' . esc_attr( $role ) . '][]" value="' . esc_attr( $cap ) . '"' . checked( in_array( $cap, Permissions::current( $role ), true ), true, false ) . ' aria-label="' . esc_attr( $label ) . '"></td>';
			}
			echo '<td data-label="' . esc_attr__( 'Owner', 'hvacb' ) . '"><input type="checkbox" checked disabled aria-label="' . esc_attr( $label ) . '"></td></tr>';
		}
		foreach ( Permissions::manager_only() as $cap => $label ) {
			echo '<tr><td>' . esc_html( $label ) . '</td>';
			foreach ( array_keys( Permissions::roles() ) as $role ) {
				$rl = (string) ( Permissions::roles()[ $role ] ?? $role );
				if ( \HVACB\Core\AccessControl::MANAGER_ROLE === $role ) {
					echo '<td data-label="' . esc_attr( $rl ) . '"><input type="checkbox" name="perm[' . esc_attr( $role ) . '][]" value="' . esc_attr( $cap ) . '"' . checked( in_array( $cap, Permissions::current( $role ), true ), true, false ) . ' aria-label="' . esc_attr( $label ) . '"></td>';
				} else {
					echo '<td data-label="' . esc_attr( $rl ) . '">&mdash;</td>';
				}
			}
			echo '<td data-label="' . esc_attr__( 'Owner', 'hvacb' ) . '"><input type="checkbox" checked disabled aria-label="' . esc_attr( $label ) . '"></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Always on for Staff and Managers: signing in, bookings, and (for Managers) the Team and settings screens.', 'hvacb' ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Save permissions', 'hvacb' ) . '</button></p></form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Go back to the recommended settings?', 'hvacb' ) ) . '\');"><input type="hidden" name="action" value="hvacb_permissions_reset">';
		wp_nonce_field( self::NONCE );
		echo '<p><button class="button">' . esc_html__( 'Reset to recommended', 'hvacb' ) . '</button></p></form></div></div>';
	}
}