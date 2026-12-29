<?php
namespace HVACB\Admin;

use HVACB\Catalogue\BookableCatalogue;
use HVACB\Support\PhoneNormalizer;
use HVACB\Team\Assignment;
use HVACB\Team\TeamServices;
use HVACB\Team\TeamStore;

defined( 'ABSPATH' ) || exit;

/** Team > member: phone number and the services this person takes on. */
final class TeamProfile {

	public static function register(): void {
		add_action( 'admin_post_hvacb_team_profile', array( __CLASS__, 'save' ) );
	}

	public static function phone( int $staff_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT phone FROM {$wpdb->prefix}hvacb_staff WHERE id = %d", $staff_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function save(): void {
		if ( ! current_user_can( TeamPage::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), TeamPage::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$id = absint( $_POST['member'] ?? 0 );
		if ( ! $id || ! TeamStore::find( $id ) ) {
			wp_safe_redirect( add_query_arg( 'page', TeamPage::PAGE, admin_url( 'admin.php' ) ) );
			exit;
		}
		$back  = array( 'page' => TeamPage::PAGE, 'member' => $id );
		$raw   = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );
		$phone = '' === $raw ? '' : PhoneNormalizer::normalize( $raw );
		if ( '' !== $raw && ! PhoneNormalizer::is_valid( $phone ) ) {
			$back['error'] = rawurlencode( __( 'That phone number does not look right. Enter a mobile number with its country code if it is not local.', 'hvacb' ) );
			wp_safe_redirect( add_query_arg( $back, admin_url( 'admin.php' ) ) );
			exit;
		}
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'hvacb_staff', array( 'phone' => $phone, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) );
		$all     = isset( $_POST['all_services'] );
		$chosen  = $all ? array() : array_map( 'absint', (array) wp_unslash( $_POST['services'] ?? array() ) );
		TeamServices::save( $id, $chosen );
		$back['saved'] = 1;
		wp_safe_redirect( add_query_arg( $back, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render( array $m ): void {
		$id       = (int) $m['id'];
		$mine     = TeamServices::for_staff( $id );
		$products = BookableCatalogue::bookable();
		$one      = strtolower( Assignment::word() );
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Contact and services', 'hvacb' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_team_profile"><input type="hidden" name="member" value="' . $id . '">';
		wp_nonce_field( TeamPage::NONCE );
		echo '<p><label><strong>' . esc_html__( 'Phone', 'hvacb' ) . '</strong><br><input type="tel" name="phone" class="regular-text" value="' . esc_attr( self::phone( $id ) ) . '"></label><br><span class="description">' . esc_html( sprintf( /* translators: %s: team word */ __( 'Used to reach this %s and to share job details on WhatsApp.', 'hvacb' ), $one ) ) . '</span></p>';
		echo '<p><strong>' . esc_html__( 'Services', 'hvacb' ) . '</strong><br><label><input type="checkbox" name="all_services" value="1"' . checked( ! $mine, true, false ) . '> ' . esc_html__( 'Can take on every service', 'hvacb' ) . '</label></p>';
		if ( $products ) {
			echo '<p class="description">' . esc_html__( 'Or choose only the services this person does:', 'hvacb' ) . '</p><div style="columns:2;max-width:640px">';
			foreach ( $products as $p ) {
				$pid = (int) $p['product_id'];
				echo '<label style="display:block;margin:0 0 4px"><input type="checkbox" name="services[]" value="' . $pid . '"' . checked( in_array( $pid, $mine, true ), true, false ) . '> ' . esc_html( (string) $p['name'] ) . '</label>';
			}
			echo '</div>';
		}
		echo '<p class="description">' . esc_html__( 'Ticking "every service" overrides the list. Automatic assignment and the booking form only offer people who can do the service booked.', 'hvacb' ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';
	}
}
