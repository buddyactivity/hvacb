<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\QuoteDrafts;
use HVACB\Integrations\BitCRM\BitCRMGateway;

defined( 'ABSPATH' ) || exit;

/**
 * One staff-facing internal-notes surface for every booking type.
 * Append-only notes belong to booking history, not quotation options or
 * FluentCart invoice/payment comments. No customer endpoint.
 *
 * Each note is also copied (read-only copy) onto the customer's Bit CRM contact
 * and deal so the business owner sees the full story in Bit CRM. The booking
 * page stays the single place staff type notes.
 */
final class BookingNotes {
	const HOOK = 'hvacb_booking_internal_note';

	public static function register(): void {
		add_action( 'admin_post_' . self::HOOK, array( __CLASS__, 'handle' ) );
		// Notes written before the booking was linked to Bit CRM are copied once it syncs.
		add_action( 'hvacb_crm_synced', array( __CLASS__, 'mirror_after_sync' ), 20, 1 );
	}

	public static function mirror_after_sync( $booking_id ): void {
		self::mirror_to_crm( (int) $booking_id );
	}

	/**
	 * Copy this booking's internal notes to Bit CRM (contact and deal). Safe to
	 * repeat: each note has a fixed title, so it is updated in place, never duplicated.
	 * A Bit CRM problem never blocks saving a note.
	 */
	public static function mirror_to_crm( int $booking_id ): void {
		try {
			if ( $booking_id < 1 || ! BitCRMGateway::available() ) { return;
			}
			$booking = ( new BookingRepository() )->find( $booking_id );
			if ( ! $booking || ! empty( $booking['is_test'] ) ) { return;
			}
			$contact = (int) ( $booking['crm_contact_id'] ?? 0 );
			$deal    = (int) ( $booking['crm_deal_id'] ?? 0 );
			if ( ! $contact && ! $deal ) { return;
			}
			global $wpdb;
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id,title,message,created_at FROM {$wpdb->prefix}hvacb_booking_activity
				WHERE business_id = %d AND booking_id = %d AND event_type = %s ORDER BY id ASC LIMIT 100",
				(int) $booking['business_id'], $booking_id, 'booking_internal_note'
			), ARRAY_A ) ?: array();
			foreach ( $rows as $row ) {
				$title   = 'Staff note #' . (int) $row['id'] . ' — booking ' . (string) $booking['booking_id'];
				$details = (string) $row['title'] . ' · ' . get_date_from_gmt( (string) $row['created_at'], 'M j, Y g:i a' ) . "\n\n" . (string) $row['message'];
				if ( $contact ) { BitCRMGateway::ensure_note( $contact, BitCRMGateway::contact_module(), $title, $details );
				}
				if ( $deal ) {    BitCRMGateway::ensure_note( $deal, BitCRMGateway::deal_module(), $title, $details );
				}
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	public static function render( array $booking ): void {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) || ! Scope::can_see( $booking ) ) { return;
		}
		global $wpdb;
		$id = (int) $booking['id'];
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT title,message,created_at FROM {$wpdb->prefix}hvacb_booking_activity
			WHERE business_id = %d AND booking_id = %d AND event_type = %s
			ORDER BY id DESC LIMIT 20",
			(int) $booking['business_id'], $id, 'booking_internal_note'
		), ARRAY_A ) ?: array();
		$historical = QuoteDrafts::for_booking( $id );
		$old_note = $historical ? trim( (string) ( $historical['notes'] ?? '' ) ) : '';
		echo '<section class="hvacb-notes-card" id="hvacb-notes" aria-labelledby="hvacb-notes-heading">';
		echo '<div class="hvacb-notes-header"><div><p class="hvacb-section-kicker">' . esc_html__( 'Staff only', 'hvacb' ) . '</p>';
		echo '<h2 id="hvacb-notes-heading">' . esc_html__( 'Internal notes', 'hvacb' ) . '</h2></div>';
		echo '<span class="hvacb-notes-private">' . esc_html__( 'Not visible to customers', 'hvacb' ) . '</span></div>';
		echo '<p class="description">' . esc_html__( 'Keep inspection findings, customer conversations and work details here. New notes appear once in the booking record, with their author and time, and are copied to the customer’s record.', 'hvacb' ) . '</p>';
		if ( isset( $_GET['hvacb_note_saved'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Internal note added to this booking.', 'hvacb' ) . '</p></div>';
		}
		if ( $rows || '' !== $old_note ) {
			echo '<div class="hvacb-note-list">';
			foreach ( array_slice( $rows, 0, 3 ) as $row ) { self::note_entry( $row );
			}
			if ( count( $rows ) > 3 ) {
				echo '<details class="hvacb-note-older"><summary>' . esc_html( sprintf(
					__( 'Show %d older notes', 'hvacb' ), count( $rows ) - 3
				) ) . '</summary>';
				foreach ( array_slice( $rows, 3 ) as $row ) { self::note_entry( $row );
				}
				echo '</details>';
			}
			if ( '' !== $old_note ) {
				echo '<details class="hvacb-previous-quote-notes"><summary>' . esc_html__( 'Previous quotation inspection note (historical)', 'hvacb' ) . '</summary><p>' .
					nl2br( esc_html( $old_note ) ) . '</p></details>';
			}
			echo '</div>';
		} else {
			echo '<p class="hvacb-cell-sub">' . esc_html__( 'No internal notes yet.', 'hvacb' ) . '</p>';
		}
		echo '<details class="hvacb-add-note"><summary>' . esc_html__( '+ Add internal note', 'hvacb' ) . '</summary>';
		echo '<form method="post" class="hvacb-note-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::HOOK ) . '">';
		echo '<input type="hidden" name="booking" value="' . $id . '">';
		echo '<input type="hidden" name="note_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		wp_nonce_field( 'hvacb_internal_note_' . $id );
		echo '<label for="hvacb-new-note-' . $id . '"><strong>' . esc_html__( 'Add staff note', 'hvacb' ) . '</strong></label>';
		echo '<textarea id="hvacb-new-note-' . $id . '" name="note" rows="3" maxlength="2000" required placeholder="' .
			esc_attr__( 'Inspection findings, customer discussion or next steps…', 'hvacb' ) . '"></textarea>';
		echo '<div class="hvacb-note-actions"><span class="description">' .
			esc_html__( 'Append-only staff record. It does not edit quotations or invoices.', 'hvacb' ) .
			'</span><button type="submit" class="button">' . esc_html__( 'Save internal note', 'hvacb' ) . '</button></div></form></details></section>';
	}

	private static function note_entry( array $row ): void {
		echo '<article class="hvacb-note-entry"><div class="hvacb-note-entry-meta"><strong>' .
			esc_html( (string) $row['title'] ) . '</strong><time>' .
			esc_html( get_date_from_gmt( (string) $row['created_at'], 'M j, Y g:i a' ) ) .
			'</time></div><div>' . nl2br( esc_html( (string) $row['message'] ) ) . '</div></article>';
	}

	public static function handle(): void {
		$id = isset( $_POST['booking'] ) ? absint( $_POST['booking'] ) : 0;
		if ( ! $id || ! current_user_can( 'hvacb_manage_bookings' ) ||
			! isset( $_POST['_wpnonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'hvacb_internal_note_' . $id ) ) {
			wp_die( esc_html__( 'You cannot add an internal note here.', 'hvacb' ), 403 );
		}
		$booking = ( new BookingRepository() )->find( $id );
		if ( ! $booking || ! Scope::can_see( $booking ) ) {
			wp_die( esc_html__( 'Booking not found.', 'hvacb' ), 404 );
		}
		$key = isset( $_POST['note_key'] ) ? sanitize_text_field( wp_unslash( $_POST['note_key'] ) ) : '';
		$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		if ( ! preg_match( '/^[0-9a-f-]{36}$/iD', $key ) || '' === trim( $note ) || mb_strlen( $note ) > 2000 ) {
			$error = __( 'Enter a note of up to 2,000 characters.', 'hvacb' );
		} else {
			global $wpdb;
			$user = wp_get_current_user();
			$stored = $wpdb->insert( $wpdb->prefix . 'hvacb_booking_activity', array(
				'business_id' => (int) $booking['business_id'],
				'booking_id' => $id,
				'dedupe_key' => 'internal-note:' . $id . ':' . $key,
				'event_type' => 'booking_internal_note',
				'title' => 'Staff note — ' . sanitize_text_field( (string) $user->display_name ),
				'message' => $note,
				'created_at' => current_time( 'mysql', true ),
			) );
			if ( 1 === (int) $stored ) {
				self::mirror_to_crm( $id ); // copy to the Bit CRM contact and deal; never blocks the save
				wp_safe_redirect( add_query_arg( 'hvacb_note_saved', '1', Scope::detail_url( $id ) ) . '#hvacb-notes' );
				exit;
			}
			$error = __( 'The note was not added, or this form was already submitted. Refresh the booking before trying again.', 'hvacb' );
		}
		wp_safe_redirect( add_query_arg( 'hvacb_error', rawurlencode( $error ), Scope::detail_url( $id ) ) . '#hvacb-notes' );
		exit;
	}
}
