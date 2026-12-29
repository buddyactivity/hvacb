<?php
namespace HVACB\Booking;

use HVACB\Admin\Bookings\Scope;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Explicit customer authorization for the EXACT quotation revision sent.
 * An emailed bearer link permits quote review only, not WordPress login.
 */
final class QuoteFlow {
	const DECIDE = 'hvacb_quote_decision';

	public static function register(): void {
		add_action( 'template_redirect', array( __CLASS__, 'public_view' ), 1 );
		add_action( 'admin_post_' . self::DECIDE, array( __CLASS__, 'customer_decision' ) );
		add_action( 'admin_post_nopriv_' . self::DECIDE, array( __CLASS__, 'customer_decision' ) );
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_quotes';
	}

	/** Append-only decision and staff-action history. Never store bearer tokens. */
	private static function audit( array $quote, string $event, int $actor = 0, string $name = '', string $note = '', string $ip_hash = '', string $option_key = '' ): bool {
		global $wpdb;
		return false !== $wpdb->insert( $wpdb->prefix . 'hvacb_quote_events', array(
			'business_id' => (int) $quote['business_id'],
			'quote_id' => (int) $quote['id'],
			'version' => (int) $quote['version'],
			'event_type' => $event,
			'option_key' => $option_key,
			'actor_user_id' => $actor,
			'signed_name' => $name,
			'decision_note' => $note,
			'decision_ip_hash' => $ip_hash,
			'created_at' => current_time( 'mysql', true ),
		) );
	}

	private static function secure( array $quote, string $token ): bool {
		return '' !== (string) ( $quote['token_hash'] ?? '' ) && strlen( $token ) >= 40
			&& hash_equals( (string) $quote['token_hash'], hash( 'sha256', $token ) )
			&& ! empty( $quote['token_expires_at'] ) && (string) $quote['token_expires_at'] > current_time( 'mysql', true )
			&& (int) $quote['decision_version'] === (int) $quote['version'];
	}

	public static function public_url( int $quote_id, string $token ): string {
		return add_query_arg( array( 'hvacb_quote' => $quote_id, 'access' => $token ), home_url( '/' ) );
	}

	/** Managers send every quote; assigned staff may send only within configured limits. */
	public static function send( array $booking, int $actor ) {
		global $wpdb;
		$quote = QuoteDrafts::for_booking( (int) $booking['id'] );
		if ( ! $quote ) { return new \WP_Error( 'quote_not_found', __( 'Start and save a quotation before sending.', 'hvacb' ) );
		}
		$permission = QuotePolicy::can_send( $booking, $quote, $actor );
		if ( is_wp_error( $permission ) ) { return $permission;
		}
		if ( ! $quote || ! in_array( (string) $quote['status'], array( 'draft', 'sent' ), true )
			|| empty( $booking['is_enquiry'] ) || 'success' !== (string) $booking['status'] || ( new BookingRepository() )->order_link( (int) $booking['id'] ) ) {
			return new \WP_Error( 'quote_send_invalid', __( 'This enquiry is not eligible for sending a quotation.', 'hvacb' ) );
		}
		if ( empty( $booking['email_verified'] ) || ! is_email( (string) $booking['customer_email'] ) ) {
			return new \WP_Error( 'quote_email_unverified', __( 'Verify the customer email before sending a quotation.', 'hvacb' ) );
		}
		$lines = QuoteDrafts::lines( $quote );
		$billing = json_decode( (string) ( $quote['billing_json'] ?? '' ), true );
		$billing = is_array( $billing ) ? $billing : array();
		if ( '' === trim( (string) ( $billing['line1'] ?? '' ) ) ||
			'' === trim( (string) ( $billing['city'] ?? '' ) ) ||
			! preg_match( '/^[A-Z]{2}$/D', strtoupper( (string) ( $billing['country'] ?? '' ) ) ) ) {
			return new \WP_Error( 'quote_billing_incomplete', __( 'Confirm the customer billing street, city and country before sending.', 'hvacb' ) );
		}
		if ( in_array( strtoupper( (string) $billing['country'] ), array( 'IN', 'US' ), true ) &&
			( '' === trim( (string) ( $billing['state'] ?? '' ) ) || '' === trim( (string) ( $billing['postcode'] ?? '' ) ) ) ) {
			return new \WP_Error( 'quote_billing_region_required', __( 'Billing state and postal code are required for this country.', 'hvacb' ) );
		}
		$pricing = QuotePricing::preview( $booking, $lines, $billing );
		if ( is_wp_error( $pricing ) ) { return $pricing;
		}
		$stored = QuoteDrafts::pricing( $quote );
		if ( ! isset( $stored['native_revision'] ) ||
			! hash_equals( (string) $stored['native_revision'], (string) $pricing['native_revision'] ) ||
			(int) ( $stored['total_minor'] ?? -1 ) !== (int) $pricing['total_minor'] ) {
			return new \WP_Error( 'quote_reprice_required', __( 'Prices changed in Orders. Save a new quotation revision before sending.', 'hvacb' ) );
		}
		if ( QuoteOptions::enabled( $quote ) ) {
			if ( QuoteOptions::has_duplicated_choices( $quote ) ) { return new \WP_Error( 'quote_options_identical', __( 'Two or more quotation options contain the same work, price and terms. Make each alternative meaningfully different before sending.', 'hvacb' ) );
			}
			$all = QuoteOptions::all( $quote );
			$repriced = QuoteOptions::reprice_all( $booking, $all, $billing );
			if ( is_wp_error( $repriced ) ) { return $repriced;
			}
			foreach ( QuoteOptions::KEYS as $key ) {
				$original = (array) ( $all[$key]['pricing'] ?? array() );
				$current = (array) $repriced[$key]['pricing'];
				if ( (string) ( $original['native_revision'] ?? '' ) !== (string) ( $current['native_revision'] ?? '' )
					|| (int) ( $original['total_minor'] ?? -1 ) !== (int) $current['total_minor']
					|| 'address_required' === (string) ( $current['tax_status'] ?? '' ) ) {
					return new \WP_Error( 'quote_option_reprice_required', __( 'An option changed in Orders. Save a new quote revision before sending.', 'hvacb' ) );
				}
			}
		}
		if ( 'address_required' === $pricing['tax_status'] ) {
			return new \WP_Error( 'quote_address_required', __( 'Enter complete billing details and recalculate tax before sending.', 'hvacb' ) );
		}
		$token = wp_generate_password( 60, false, false );
		$now = current_time( 'mysql', true );
		$expires = gmdate( 'Y-m-d H:i:s', time() + 14 * DAY_IN_SECONDS );
		$rows = $wpdb->update( self::table(), array(
			'status' => 'sent', 'token_hash' => hash( 'sha256', $token ), 'token_expires_at' => $expires,
			'sent_at' => $now, 'decision_version' => (int) $quote['version'], 'selected_option_key' => '', 'last_mail_error' => '',
			'updated_by' => $actor, 'updated_at' => $now,
		), array( 'id' => (int) $quote['id'], 'status' => (string) $quote['status'], 'version' => (int) $quote['version'], 'token_hash' => (string) $quote['token_hash'] ) );
		if ( 1 !== (int) $rows ) { return new \WP_Error( 'quote_send_conflict', __( 'This quotation changed. Reload and try again.', 'hvacb' ) );
		}
		if ( ! self::audit( $quote, 'sent', $actor ) ) {
			return new \WP_Error( 'quote_audit_failed', __( 'Quote saved but action history could not be recorded. Do not send until reviewed.', 'hvacb' ) );
		}
		$url = self::public_url( (int) $quote['id'], $token );
		if ( ! self::send_email( $booking, $pricing, $url, $quote ) ) {
			$wpdb->update( self::table(), array( 'last_mail_error' => 'wp_mail_failed' ), array( 'id' => (int) $quote['id'] ) );
			return new \WP_Error( 'quote_mail_failed', __( 'The quotation was prepared but email delivery failed. Use Resend quotation to retry.', 'hvacb' ) );
		}
		do_action( 'hvacb_quote_sent', (int) $booking['id'], (int) $quote['id'], (int) $quote['version'] );
		return QuoteDrafts::for_booking( (int) $booking['id'] );
	}

	private static function send_email( array $booking, array $pricing, string $url, array $quote ): bool {
		$money = Currency::format( (int) $pricing['total_minor'], (string) $pricing['currency'] );
		if ( QuoteOptions::enabled( $quote ) ) {
			$totals = array();
			foreach ( QuoteOptions::all( $quote ) as $option ) { $totals[] = (int) ( $option['pricing']['total_minor'] ?? 0 );
			}
			$money = sprintf( __( 'Choose from %s to %s', 'hvacb' ),
				Currency::format( min( $totals ), (string) $pricing['currency'] ),
				Currency::format( max( $totals ), (string) $pricing['currency'] ) );
		}
		$title = __( 'Please review your service quotation', 'hvacb' );
		$message = '<h2>' . esc_html( $title ) . '</h2><p>' .
			esc_html( sprintf( __( 'Your service quotation for booking %s is ready to review.', 'hvacb' ), (string) $booking['booking_id'] ) ) .
			'</p><p><strong>' . esc_html( $money ) . '</strong></p><p><a href="' . esc_url( $url ) . '">' .
			esc_html__( 'Review and respond to quotation', 'hvacb' ) . '</a></p><p>' .
			esc_html__( 'Please review the itemized work, choose one option if alternatives are offered, and approve only your selected price. This link expires in 14 days and does not sign you in.', 'hvacb' ) . '</p>';
		$wrapper = '\HVACB\Notifications\TransactionalLayout';
		$brand = '\HVACB\Marketing\CampaignBuilder';
		if ( class_exists( $wrapper ) && class_exists( $brand ) ) {
			$message = $wrapper::wrap( $brand::brand(), $title, $message );
		}
		return (bool) wp_mail( (string) $booking['customer_email'], $title, $message, array( 'Content-Type: text/html; charset=UTF-8' ) );
	}


	/**
	 * Record a staff-attested verbal customer agreement.
	 *
	 * This is not a customer e-signature, not an account login, and not proof of
	 * customer identity. The authorized manager records how the customer agreed
	 * to this exact saved price/scope. Retains the same native order safeguards.
	 */
	public static function record_verbal_approval( array $booking, int $actor, int $version, string $option_key, string $channel, string $note, bool $attested ) {
		global $wpdb;
		if ( $actor < 1 || $actor !== get_current_user_id()
			|| ! current_user_can( 'hvacb_manage_settings' )
			|| ! current_user_can( 'hvacb_manage_bookings' )
			|| ! \HVACB\Admin\Bookings\Scope::can_see( $booking ) ) {
			return new \WP_Error( 'quote_recording_denied', __( 'Only an authorized manager or owner can record customer verbal agreement.', 'hvacb' ) );
		}
		if ( ! $attested || ! in_array( $channel, array( 'phone', 'in_person' ), true ) ) {
			return new \WP_Error( 'quote_verbal_confirmation_missing', __( 'Confirm how the customer agreed to the final scope and price.', 'hvacb' ) );
		}
		if ( 'success' !== (string) ( $booking['status'] ?? '' ) || empty( $booking['is_enquiry'] )
			|| ( new BookingRepository() )->order_link( (int) $booking['id'] ) ) {
			return new \WP_Error( 'quote_recording_not_open', __( 'An open, unconverted estimate booking is required.', 'hvacb' ) );
		}
		$quote = QuoteDrafts::for_booking( (int) $booking['id'] );
		if ( ! $quote || (int) $quote['business_id'] !== (int) $booking['business_id']
			|| ! in_array( (string) $quote['status'], array( 'draft', 'sent' ), true )
			|| $version !== (int) $quote['version']
			|| ! QuoteOptions::valid_selection( $quote, $option_key ) ) {
			return new \WP_Error( 'quote_recording_conflict', __( 'The quotation changed or the option is unavailable. Reload before confirming.', 'hvacb' ) );
		}
		$option = QuoteOptions::choice( $quote, $option_key );
		if ( ! $option ) { return new \WP_Error( 'quote_recording_option_invalid', __( 'Choose the agreed quotation option.', 'hvacb' ) );
		}
		$billing = json_decode( (string) ( $quote['billing_json'] ?? '' ), true );
		$billing = is_array( $billing ) ? $billing : array();
		$preview = QuotePricing::preview( $booking, (array) $option['lines'], $billing );
		if ( is_wp_error( $preview ) ) { return $preview;
		}
		$stored = (array) ( $option['pricing'] ?? array() );
		if ( 'address_required' === (string) $preview['tax_status']
			|| empty( $stored['native_revision'] )
			|| ! hash_equals( (string) $stored['native_revision'], (string) $preview['native_revision'] )
			|| (int) ( $stored['total_minor'] ?? -1 ) !== (int) $preview['total_minor']
			|| (string) $preview['currency'] !== (string) $quote['currency'] ) {
			return new \WP_Error( 'quote_recording_reprice', __( 'Tax or catalogue pricing changed. Save and agree a new quotation before approving.', 'hvacb' ) );
		}
		$channel_label = 'phone' === $channel ? 'Phone call' : 'In-person conversation';
		$note = mb_substr( sanitize_textarea_field( $note ), 0, 1700 );
		$evidence = $channel_label . ': manager confirms customer verbally agreed to the saved option, scope and total. '
			. ( '' !== $note ? 'Context: ' . $note : '' );
		$now = current_time( 'mysql', true );
		$table = self::table();
		$wpdb->query( 'START TRANSACTION' );
		$updated = $wpdb->update( $table, array(
			'status' => 'approved', 'decision_version' => $version,
			'selected_option_key' => $option_key, 'decided_at' => $now,
			'signed_name' => '', 'decision_note' => $evidence, 'decision_ip_hash' => '',
			'token_hash' => '', 'token_expires_at' => null,
			'updated_by' => $actor, 'updated_at' => $now,
		), array(
			'id' => (int) $quote['id'], 'business_id' => (int) $booking['business_id'],
			'status' => (string) $quote['status'], 'version' => $version,
			'token_hash' => (string) $quote['token_hash'],
		) );
		if ( 1 !== (int) $updated || ! self::audit( $quote, 'approved_verbal', $actor, '', $evidence, '', $option_key ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'quote_verbal_save_failed', __( 'Could not securely record customer agreement. Reload before trying again.', 'hvacb' ) );
		}
		$wpdb->query( 'COMMIT' );
		do_action( 'hvacb_quote_approved', (int) $booking['id'], (int) $quote['id'], $version );
		return QuoteDrafts::for_booking( (int) $booking['id'] );
	}

	/** Verifies manager-attested consent for exactly this version and chosen option. */
	public static function has_verbal_approval( array $quote ): bool {
		if ( 'approved' !== (string) ( $quote['status'] ?? '' )
			|| (int) ( $quote['decision_version'] ?? 0 ) !== (int) ( $quote['version'] ?? -1 )
			|| ! QuoteOptions::valid_selection( $quote, (string) ( $quote['selected_option_key'] ?? '' ) ) ) { return false;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'hvacb_quote_events';
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE business_id=%d AND quote_id=%d AND version=%d AND event_type=%s AND actor_user_id>0 AND option_key=%s ORDER BY id DESC LIMIT 1",
			(int) $quote['business_id'], (int) $quote['id'],
			(int) $quote['version'], 'approved_verbal', (string) $quote['selected_option_key']
		) );
	}

	public static function reopen( array $booking, int $actor ) {
		global $wpdb;
		if ( ! current_user_can( 'hvacb_manage_settings' ) ) { return new \WP_Error( 'quote_reopen_denied', __( 'Only a manager may reopen quotations.', 'hvacb' ) );
		}
		$quote = QuoteDrafts::for_booking( (int) $booking['id'] );
		if ( ! $quote || ! in_array( (string) $quote['status'], array( 'sent', 'declined', 'changes_requested', 'approved' ), true ) || empty( $booking['is_enquiry'] ) || ( new BookingRepository() )->order_link( (int) $booking['id'] ) ) {
			return new \WP_Error( 'quote_reopen_invalid', __( 'This quotation cannot be reopened.', 'hvacb' ) );
		}
		$updated = $wpdb->update( self::table(), array(
			'status' => 'draft', 'token_hash' => '', 'token_expires_at' => null, 'decision_version' => 0, 'selected_option_key' => '',
			'signed_name' => '', 'decision_note' => null, 'decision_ip_hash' => '',
			'updated_by' => $actor, 'updated_at' => current_time( 'mysql', true ),
		), array( 'id' => (int) $quote['id'], 'status' => (string) $quote['status'] ) );
		if ( 1 === (int) $updated ) {
			self::audit( $quote, 'reopened', $actor );
			return QuoteDrafts::for_booking( (int) $booking['id'] );
		}
		return
			new \WP_Error( 'quote_reopen_conflict', __( 'The quotation changed. Reload before retrying.', 'hvacb' ) );
	}

	private static function locate( int $id ) {
		global $wpdb;
		if ( $id < 1 ) { return null;
		}
		$table = self::table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
	}

	public static function public_view(): void {
		if ( ! isset( $_GET['hvacb_quote'] ) ) { return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		$id = absint( $_GET['hvacb_quote'] );
		$token = isset( $_GET['access'] ) ? sanitize_text_field( wp_unslash( $_GET['access'] ) ) : '';
		$quote = self::locate( $id );
		if ( ! $quote || 'sent' !== (string) $quote['status'] || ! self::secure( $quote, $token ) ) {
			wp_die( esc_html__( 'This quotation link is no longer available. Contact the business for a fresh quotation.', 'hvacb' ), esc_html__( 'Quotation unavailable', 'hvacb' ), array( 'response' => 404 ) );
		}
		$booking = ( new BookingRepository() )->find( (int) $quote['booking_id'] );
		if ( ! $booking || empty( $booking['is_enquiry'] ) || 'success' !== (string) $booking['status'] ) {
			wp_die( esc_html__( 'This quotation is no longer open.', 'hvacb' ), '', array( 'response' => 404 ) );
		}
		$options = QuoteOptions::all( $quote );
		$multi = QuoteOptions::enabled( $quote );
		$body = '<div style="max-width:850px;margin:25px auto;padding:16px;font:16px/1.5 system-ui,sans-serif">';
		$body .= '<h1>' . esc_html__( 'Your service quotation', 'hvacb' ) . '</h1>';
		$body .= '<p>' . esc_html( $booking['booking_id'] ) . ' · ' . esc_html__( 'Valid until', 'hvacb' ) . ' ' . esc_html( get_date_from_gmt( $quote['token_expires_at'], 'M j, Y' ) ) . '</p>';
		if ( $multi ) {
			$body .= '<p>' . esc_html__( 'Choose one option before approving. You can decline or request changes without selecting an option. Only your approved choice becomes the service order.', 'hvacb' ) . '</p>';
		}
		$cards = array();
		foreach ( $options as $key => $option ) {
			$pricing = is_array( $option['pricing'] ?? null ) ? $option['pricing'] : array();
			if ( 'address_required' === (string) ( $pricing['tax_status'] ?? '' ) || ! isset( $pricing['total_minor'] ) ) {
				wp_die( esc_html__( 'A final tax calculation is required. Contact the business.', 'hvacb' ), '', array( 'response' => 409 ) );
			}
			$card = '<section style="border:1px solid #ccc;border-radius:12px;padding:16px;margin-bottom:18px">';
			// Do not imply a commercial recommendation merely because this is the
			// middle option. The owner controls the option title and scope.
			$card .= '<h2>' . esc_html( (string) $option['title'] ) . '</h2>';
			$card .= '<p style="font-size:24px;font-weight:700">' . esc_html( Currency::format( (int) $pricing['total_minor'], (string) $quote['currency'] ) ) . '</p>';
			$card .= '<table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left">' . esc_html__( 'Service / product', 'hvacb' ) .
				'</th><th>' . esc_html__( 'Qty', 'hvacb' ) . '</th><th style="text-align:right">' . esc_html__( 'Line subtotal', 'hvacb' ) . '</th></tr></thead><tbody>';
			foreach ( (array) $option['lines'] as $line ) {
				$card .= '<tr><td>' . esc_html( (string) $line['name'] ) . '</td><td style="text-align:center">' . (int) $line['quantity'] .
					'</td><td style="text-align:right">' . esc_html( Currency::format( (int) $line['unit_minor'] * (int) $line['quantity'], (string) $quote['currency'] ) ) . '</td></tr>';
			}
			$card .= '</tbody></table><p>' . esc_html__( 'Services and parts:', 'hvacb' ) . ' ' .
				esc_html( Currency::format( (int) ( $pricing['subtotal_minor'] ?? 0 ), (string) $quote['currency'] ) ) . '</p>';
			$card .= '<p>' . esc_html__( 'Applicable tax (included and/or additional):', 'hvacb' ) . ' ' .
				esc_html( Currency::format( (int) ( $pricing['tax_minor'] ?? 0 ), (string) $quote['currency'] ) ) . '</p>';
			if ( '' !== (string) ( $option['public_notes'] ?? '' ) ) {
				$card .= '<p><strong>' . esc_html__( 'Scope, exclusions and terms:', 'hvacb' ) . '</strong> ' .
					nl2br( esc_html( (string) $option['public_notes'] ) ) . '</p>';
			}
			$card .= '</section>';
			$cards[$key] = $card;
		}
		// Option selection is mandatory for approval; decline/change requests need no selection.
		$body .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$body .= '<input type="hidden" name="action" value="' . esc_attr( self::DECIDE ) . '">';
		$body .= '<input type="hidden" name="quote_id" value="' . (int) $quote['id'] . '">';
		$body .= '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
		foreach ( $cards as $key => $card ) {
			$body .= '<label style="display:block;margin-bottom:8px">' .
				'<input type="radio" name="option_key" value="' . esc_attr( $key ) . '"' .
				( ! $multi ? ' checked' : '' ) . '> ' .
				esc_html( (string) $options[$key]['title'] ) .
				' — ' . esc_html( Currency::format( (int) $options[$key]['pricing']['total_minor'], (string) $quote['currency'] ) ) . '</label>';
			$body .= $card;
		}
		$body .= '<p><label>' . esc_html__( 'Your full name', 'hvacb' ) . ' <input name="signed_name" required maxlength="191" style="width:100%"></label></p>';
		$body .= '<p><label>' . esc_html__( 'Optional note or requested changes', 'hvacb' ) . '<textarea name="note" rows="3" maxlength="2000" style="width:100%"></textarea></label></p>';
		$body .= '<p><label><input type="checkbox" name="consent" value="1"> ' . esc_html__( 'I have reviewed the itemized scope and total for my selected option, and authorize only that option if I choose Approve.', 'hvacb' ) . '</label></p>';
		$body .= '<p><button name="decision" value="approve">' . esc_html__( 'Approve quotation', 'hvacb' ) . '</button> ' .
			'<button name="decision" value="changes">' . esc_html__( 'Request changes', 'hvacb' ) . '</button> ' .
			'<button name="decision" value="decline">' . esc_html__( 'Decline', 'hvacb' ) . '</button></p></form></div>';
		wp_die( $body, esc_html__( 'Review quotation', 'hvacb' ), array( 'response' => 200 ) );
	}

	public static function customer_decision(): void {
		global $wpdb;
		nocache_headers();
		$id = absint( $_POST['quote_id'] ?? 0 );
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$name = isset( $_POST['signed_name'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['signed_name'] ) ), 0, 191 ) : '';
		$option_key = isset( $_POST['option_key'] ) ? sanitize_key( wp_unslash( $_POST['option_key'] ) ) : '';
		$note = isset( $_POST['note'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['note'] ) ), 0, 2000 ) : '';
		$quote = self::locate( $id );
		if ( ! $quote || 'sent' !== (string) $quote['status'] || ! self::secure( $quote, $token )
			|| ! in_array( $decision, array( 'approve', 'decline', 'changes' ), true ) || '' === trim( $name )
			|| ( 'approve' === $decision && ( empty( $_POST['consent'] ) || ! QuoteOptions::valid_selection( $quote, $option_key ) ) ) ) {
			wp_die( esc_html__( 'The quotation response is invalid, expired or already submitted.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$booking = ( new BookingRepository() )->find( (int) $quote['booking_id'] );
		if ( ! $booking || empty( $booking['is_enquiry'] ) || 'success' !== (string) $booking['status'] ) {
			wp_die( esc_html__( 'This request is no longer open.', 'hvacb' ), '', array( 'response' => 409 ) );
		}
		$selected = 'approve' === $decision ? QuoteOptions::choice( $quote, $option_key ) : null;
		$pricing = $selected ? (array) $selected['pricing'] : QuoteDrafts::pricing( $quote );
		if ( 'approve' === $decision && 'address_required' === (string) ( $pricing['tax_status'] ?? '' ) ) {
			wp_die( esc_html__( 'Final tax details must be confirmed before approving.', 'hvacb' ), '', array( 'response' => 409 ) );
		}
		$state = array( 'approve' => 'approved', 'decline' => 'declined', 'changes' => 'changes_requested' );
		$now = current_time( 'mysql', true );
		$wpdb->query( 'START TRANSACTION' );
		$updated = $wpdb->update( self::table(), array(
			'status' => $state[ $decision ], 'token_hash' => '', 'token_expires_at' => null,
			'selected_option_key' => 'approve' === $decision ? $option_key : '',
			'decided_at' => $now, 'decision_version' => (int) $quote['version'],
			'signed_name' => $name, 'decision_note' => $note,
			'decision_ip_hash' => hash( 'sha256', wp_salt( 'auth' ) . '|' . (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ),
			'updated_at' => $now,
		), array( 'id' => $id, 'status' => 'sent', 'version' => (int) $quote['version'], 'token_hash' => (string) $quote['token_hash'] ) );
		if ( 1 !== (int) $updated ) {
			$wpdb->query( 'ROLLBACK' );
			wp_die( esc_html__( 'This quotation was already responded to or changed.', 'hvacb' ), '', array( 'response' => 409 ) );
		}
		$ip_hash = hash( 'sha256', wp_salt( 'auth' ) . '|' . (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		if ( ! self::audit( $quote, $state[ $decision ], 0, $name, $note, $ip_hash, 'approve' === $decision ? $option_key : '' ) ) {
			$wpdb->query( 'ROLLBACK' );
			wp_die( esc_html__( 'Could not save the quotation authorization. Please retry.', 'hvacb' ), '', array( 'response' => 500 ) );
		}
		$wpdb->query( 'COMMIT' );
		do_action( 'hvacb_quote_' . $state[ $decision ], (int) $booking['id'], $id, (int) $quote['version'] );
		wp_die( esc_html( 'approve' === $decision ? __( 'Thank you. Your approval is recorded; the business will arrange the order and next steps.', 'hvacb' ) :
			__( 'Thank you. Your response has been sent to the business.', 'hvacb' ) ), esc_html__( 'Quotation response received', 'hvacb' ), array( 'response' => 200 ) );
	}
}
