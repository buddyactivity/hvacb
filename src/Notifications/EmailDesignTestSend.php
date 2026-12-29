<?php
/**
 * M1 controlled SMTP probe for an explicitly designated test inbox.
 *
 * This class never loads, creates or mutates a booking. It sends one synthetic
 * approved email through WordPress wp_mail and the existing extras pipeline.
 * One attempt per (approved snapshot, destination) is enforced before wp_mail.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailDesignTestSend {

	public static function send( array $input ): array {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' ) ) {
			return array( 'success' => false, 'error' => 'administrator_mailerpress_permission_required' );
		}
		if ( 'SEND ONE SYNTHETIC HVACB CONFIRMATION' !== ( $input['confirm_send'] ?? '' ) ) {
			return array( 'success' => false, 'error' => 'explicit_confirmation_required' );
		}

		$recipient = strtolower( trim( (string) ( $input['recipient_email'] ?? '' ) ) );
		if ( '' === $recipient || strlen( $recipient ) > 254 ||
			$recipient !== strtolower( sanitize_email( $recipient ) ) || ! is_email( $recipient ) ) {
			return array( 'success' => false, 'error' => 'invalid_single_recipient' );
		}
		$snapshot = EmailDesignBinding::approved();
		if ( ! $snapshot || (string) ( $snapshot['hash'] ?? '' ) !== (string) ( EmailDesignBinding::state()['approved_hash'] ?? '' ) ) {
			return array( 'success' => false, 'error' => 'no_verified_approved_snapshot' );
		}

		$facts = EmailAuthoringContext::sample_facts();
		$facts['name'] = 'Sample Customer';
		$facts['reference'] = 'HVACB-TEST-001';
		$facts['services'] = 'Synthetic HVAC service - no appointment booked';
		$facts['when'] = 'Test only - no actual appointment';
		$facts['where'] = 'Sample address - no visit';
		$facts['staff'] = 'Sample Technician';

		$native_stub = array(
			'subject' => 'NATIVE STUB MUST BE REPLACED',
			'html' => '<html><body>NATIVE STUB MUST BE REPLACED</body></html>',
		);
		$test_booking = array(
			'id' => PHP_INT_MAX,
			'booking_id' => 'HVACB-TEST-001',
			'is_test' => 1,
			'status' => 'confirmed',
			'customer_name' => 'Sample Customer',
			'customer_email' => $recipient,
			'currency' => 'INR',
			'total_minor' => 0,
			'staff_id' => 0,
			'service_location' => 'business',
			'starts_at_utc' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS * 2 ),
			'ends_at_utc' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS * 2 + HOUR_IN_SECONDS ),
		);

		$rendered = EmailDesignBinding::render( $snapshot, $facts );
		$mail = EmailDesignBinding::filter_booking( $native_stub, 'confirmed', $test_booking, $facts );
		if ( ! is_array( $rendered ) || ! is_array( $mail ) ||
			$rendered['subject'] !== ( $mail['subject'] ?? '' ) ||
			$rendered['html'] !== ( $mail['html'] ?? '' ) ||
			false !== strpos( (string) $mail['subject'] . (string) $mail['html'], '[[HVACB:' ) ||
			preg_match( '/[\r\n]/', (string) $mail['subject'] ) ) {
			return array( 'success' => false, 'error' => 'approved_design_adapter_mismatch' );
		}
		$mail = BookingMailExtras::filter( $mail, 'confirmed', $test_booking );
		$body = (string) ( $mail['html'] ?? '' );
		if ( false === strpos( $body, 'Add to Google Calendar' ) ||
			false !== strpos( $body, '[[HVACB:' ) ||
			false === stripos( $body, '</body>' ) ) {
			return array( 'success' => false, 'error' => 'calendar_or_render_preflight_failed' );
		}
		$banner = '<p style="background:#fff3cd;color:#7c2d12;padding:14px 24px;font-family:Arial,sans-serif;text-align:center;font-weight:bold">'
			. 'HVACB M1 SYSTEM TEST — THIS IS NOT A REAL SERVICE REQUEST OR APPOINTMENT. '
			. 'Do not attend or act on these fictional booking details.</p>';
		$body = preg_replace( '/<body\b[^>]*>/i', '$0' . $banner, $body, 1 );
		$subject = '[HVACB M1 TEST - NO REAL BOOKING] ' . (string) $mail['subject'];

		$hash = (string) $snapshot['hash'];
		$attempt_option = 'hvacb_email_m1_test_once_' . hash( 'sha256', $hash . "\0" . $recipient );
		$attempt = array(
			'approved_hash' => $hash,
			'recipient_hash' => hash( 'sha256', $recipient ),
			'started_at' => gmdate( 'c' ),
			'status' => 'attempt_started',
		);
		if ( ! add_option( $attempt_option, $attempt, '', false ) ) {
			$existing = get_option( $attempt_option, array() );
			return array(
				'success' => false,
				'already_attempted' => true,
				'wp_mail_accepted' => (bool) ( $existing['wp_mail_accepted'] ?? false ),
				'error' => 'one_shot_attempt_already_recorded',
			);
		}

		$failed_code = '';
		$failure_hook = static function ( $error ) use ( &$failed_code ): void {
			if ( is_wp_error( $error ) ) { $failed_code = (string) $error->get_error_code();
			}
		};
		add_action( 'wp_mail_failed', $failure_hook, 10, 1 );
		$accepted = false;
		try {
			$accepted = (bool) wp_mail(
				$recipient,
				$subject,
				$body,
				array( 'Content-Type: text/html; charset=UTF-8', 'X-HVACB-M1-Controlled-Test: 1' )
			);
		} catch ( \Throwable $e ) {
			$failed_code = 'wp_mail_threw_exception';
		} finally {
			remove_action( 'wp_mail_failed', $failure_hook, 10 );
		}
		$attempt['status'] = $accepted ? 'transport_accepted' : 'transport_failed';
		$attempt['wp_mail_accepted'] = $accepted;
		$attempt['failed_code'] = $failed_code;
		$attempt['completed_at'] = gmdate( 'c' );
		update_option( $attempt_option, $attempt, false );

		return array(
			'success' => $accepted,
			'already_attempted' => false,
			'wp_mail_accepted' => $accepted,
			'approved_hash' => $hash,
			'recipient' => $recipient,
			'synthetic_only' => true,
			'booking_created' => false,
			'mailerpress_batch_created' => false,
			'subject' => $subject,
			'error_code' => $failed_code,
			'transport_delivery_not_inbox_verified' => true,
		);
	}
}
