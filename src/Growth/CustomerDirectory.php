<?php
namespace HVACB\Growth;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Maps between Bit CRM contacts and WordPress portal users. */
class CustomerDirectory {
	public function contact_email( $contact_id ) {
		global $wpdb;
		$contact_id = absint( $contact_id );
		if ( ! $contact_id ) {
			return '';
		}
		$table = $wpdb->prefix . 'bit_crm_contacts';
		return sanitize_email( (string) $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$table} WHERE id = %d AND is_trash = 0 LIMIT 1", $contact_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function contact_id_for_user( $user_id ) {
		$user = get_userdata( absint( $user_id ) );
		if ( ! $user || empty( $user->user_email ) ) {
			return 0;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'bit_crm_contacts';
		return absint( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE email = %s AND is_trash = 0 ORDER BY id ASC LIMIT 1", sanitize_email( $user->user_email ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** The portal account for an email, or 0 when the customer has none yet. */
	public function user_id_for_email( $email ) {
		$email = sanitize_email( $email );
		return ( '' !== $email && is_email( $email ) ) ? (int) email_exists( $email ) : 0;
	}
}
