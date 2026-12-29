<?php
namespace HVACB\Identity;

use HVACB\Booking\BookingRepository;
use HVACB\Integrations\BitCRM\BitCRMGateway;
use HVACB\Storefront\Brand;
use HVACB\Support\SignedLink;

defined( 'ABSPATH' ) || exit;

/**
 * One definition of a verified email, and one click to get there.
 * Online guests prove the address with a code before they can book, so they are verified already. A booking
 * the team takes for a customer inherits an address that is already verified; an unverified one gets a
 * "Confirm your email" message, at most one per address per day. The confirm page only confirms on a button
 * press, so a mail scanner that opens the link cannot confirm for the customer.
 */
final class EmailIdentity {
	const ACTION = 'hvacb_confirm_email';
	const LINK   = 'hvacb_email_identity_link';
	const PURPOSE = 'verify_email';

	public static function register(): void {
		add_action( 'hvacb_booking_created', array( __CLASS__, 'on_booking' ), 20, 1 );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'page' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'page' ) );
		add_action( self::LINK, array( __CLASS__, 'link_crm' ), 10, 1 );
	}

	/** True when any real booking with this address was verified. */
	public static function is_verified( string $email ): bool {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email || \HVACB\Booking\BookingRules::is_sentinel( $email ) ) {
			return false;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . $wpdb->prefix . 'hvacb_bookings WHERE customer_email = %s AND email_verified = 1 AND is_test = 0 LIMIT 1', $email ) );
	}

	public static function on_booking( $booking ): void {
		if ( is_array( $booking ) && EmailIdentityRules::needs_confirmation( $booking ) ) {
			self::send( $booking, false );
		}
	}

	/** @param bool $force skip the once-a-day limit (staff pressing "send again") */
	public static function send( array $b, bool $force ): bool {
		$email = strtolower( trim( (string) $b['customer_email'] ) );
		$key   = 'hvacb_vfy_' . md5( $email );
		if ( ! $force && get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		$token = SignedLink::make( (string) $b['booking_id'], self::PURPOSE, 7 * DAY_IN_SECONDS );
		$mail  = EmailIdentityRules::mail( array(
			'name'     => (string) $b['customer_name'], 'business' => Brand::get()['name'],
			'link'     => add_query_arg( array( 'action' => self::ACTION, 't' => $token ), admin_url( 'admin-post.php' ) ),
			'portal'   => class_exists( '\BitApps\Crm\Model\Contact' ),
		) );
		$mail = apply_filters( 'hvacb_email_identity_mail', $mail, $b );
		if ( ! is_array( $mail ) ) {
			return false; // another sender took over
		}
		$sent = (bool) wp_mail( $email, $mail['subject'], $mail['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
		if ( $sent ) {
			\HVACB\Support\LastSent::mark( 'identity:confirm' );
		}
		return $sent;
	}

	/** The confirm page: GET shows a card, POST (the button) confirms. */
	public static function page(): void {
		$token = isset( $_REQUEST['t'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- the signed token is the proof
		$ref   = SignedLink::verify( $token, self::PURPOSE );
		$b     = $ref ? ( new BookingRepository() )->find_by_public_id( $ref ) : null;
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		$brand = Brand::get()['name'];
		if ( ! $b || '' === (string) $b['customer_email'] ) {
			self::card( $brand, __( 'This link has expired', 'hvacb' ), __( 'Please contact us and we will send a new one.', 'hvacb' ), '' );
		}
		$email = strtolower( (string) $b['customer_email'] );
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::confirm( $email );
			self::card( $brand, __( 'Thank you, your email is confirmed', 'hvacb' ), __( 'You will now get your invoices, receipts and booking updates.', 'hvacb' ), '' );
		}
		if ( self::is_verified( $email ) ) {
			self::card( $brand, __( 'Your email is already confirmed', 'hvacb' ), __( 'Nothing more to do.', 'hvacb' ), '' );
		}
		$form = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="t" value="' . esc_attr( $token ) . '"><button type="submit">' . esc_html__( 'Confirm my email', 'hvacb' ) . '</button></form>';
		self::card( $brand, __( 'Confirm your email', 'hvacb' ), sprintf( /* translators: %s: masked email */ __( 'Press the button to confirm %s.', 'hvacb' ), \HVACB\Support\EmailVerification::mask_email( $email ) ), $form );
	}

	private static function card( string $brand, string $title, string $text, string $form ): void {
		status_header( 200 );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title><style>body{font-family:system-ui,sans-serif;background:#f4f5f7;margin:0;padding:24px;color:#111}main{max-width:440px;margin:8vh auto;background:#fff;border-radius:12px;padding:28px;box-shadow:0 2px 12px rgba(0,0,0,.08)}h1{font-size:22px;margin:0 0 10px}p{line-height:1.5}button{margin-top:8px;padding:12px 22px;background:#1d4ed8;color:#fff;border:0;border-radius:6px;font-size:16px;font-weight:600;cursor:pointer}small{color:#666}</style></head><body><main><small>' . esc_html( $brand ) . '</small><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $text ) . '</p>' . $form . '</main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput -- every part is escaped above; $form is built from escaped parts
		exit;
	}

	/** Mark every real booking with this address verified, tell other modules, and tidy Bit CRM in the background. */
	public static function confirm( string $email ): void {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . $wpdb->prefix . "hvacb_bookings SET email_verified = 1, updated_at = UTC_TIMESTAMP() WHERE customer_email = %s AND is_test = 0 AND status <> 'failed'", $email ) );
		do_action( 'hvacb_email_verified', $email );
		if ( ! wp_next_scheduled( self::LINK, array( $email ) ) ) {
			wp_schedule_single_event( time() + 5, self::LINK, array( $email ) );
		}
	}

	/**
	 * One email, one Bit CRM contact. The provisional contact gets the confirmed address, or, when another contact
	 * already has it, the bookings and deals move there. Contacts are never deleted; each gets a note.
	 */
	public static function link_crm( $email ): void {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email || ! BitCRMGateway::available() ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, crm_contact_id, crm_deal_id FROM ' . $wpdb->prefix . 'hvacb_bookings WHERE customer_email = %s AND is_test = 0 AND crm_contact_id > 0', $email ), ARRAY_A ) ?: array();
		if ( ! $rows ) {
			return;
		}
		$plan   = EmailIdentityRules::crm_plan( BitCRMGateway::find_contact_id_by_column( 'email', $email ), array_column( $rows, 'crm_contact_id' ) );
		$module = BitCRMGateway::contact_module();
		if ( $plan['target'] < 1 ) {
			return;
		}
		if ( $plan['set_email'] ) {
			BitCRMGateway::update_contact( $plan['target'], array( 'email' => $email ) );
		}
		BitCRMGateway::ensure_note( $plan['target'], $module, 'Email confirmed', 'The customer confirmed ' . $email . ' by link.' . ( $plan['relink'] ? ' Bookings from duplicate records were moved here.' : '' ) );
		foreach ( $plan['relink'] as $old ) {
			BitCRMGateway::ensure_note( (int) $old, $module, 'Email confirmed elsewhere', 'Its bookings were moved to contact #' . $plan['target'] . ' because the email is confirmed there. This record can be removed.' );
		}
		foreach ( $rows as $r ) {
			if ( in_array( (int) $r['crm_contact_id'], $plan['relink'], true ) ) {
				$wpdb->update( $wpdb->prefix . 'hvacb_bookings', array( 'crm_contact_id' => $plan['target'] ), array( 'id' => (int) $r['id'] ), array( '%d' ), array( '%d' ) );
				if ( (int) $r['crm_deal_id'] > 0 ) {
					BitCRMGateway::update_deal( (int) $r['crm_deal_id'], array( 'contact_id' => $plan['target'] ) ); // G2: confirm the deal accepts a new contact
				}
			}
		}
		do_action( 'hvacb_contact_email_confirmed', (int) $plan['target'], $email, array_map( 'intval', $plan['relink'] ) ); // loyalty: waiting points follow the customer
	}
}
