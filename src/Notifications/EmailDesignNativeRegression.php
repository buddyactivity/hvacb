<?php
/**
 * Isolated, transactional M1 native booking-notification regression.
 *
 * Never sends email, creates an actual booking/order/contact, or publishes a campaign.
 * Requires admin permission. A short-lived synthetic booking-item fixture is always
 * rolled back. All unrelated booking-confirmation and booking-event hooks are isolated.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailDesignNativeRegression {
	const FIXTURE_ID = 9223372036854701597;

	private static function count_rows( string $table, int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE booking_id = %d", $id
		) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function run( array $input = array() ): array {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' ) ) {
			return array( 'success' => false, 'error' => 'admin_permission_required' );
		}
		if ( true !== ( $input['confirm_isolated_test'] ?? false ) ) {
			return array( 'success' => false, 'error' => 'explicit_isolated_test_confirmation_required' );
		}
		if ( empty( BookingMail::settings()['confirmed'] ) ) {
			return array( 'success' => false, 'error' => 'owner_has_disabled_confirmed_notification' );
		}
		$snapshot = EmailDesignBinding::approved();
		if ( ! $snapshot ) {
			return array( 'success' => false, 'error' => 'approved_snapshot_unavailable' );
		}

		global $wpdb, $wp_filter;
		$database_backed = true === ( $input['database_backed'] ?? false );
		$id = $database_backed ? 0 : self::FIXTURE_ID;
		$items = $wpdb->prefix . 'hvacb_booking_items';
		$notices = $wpdb->prefix . 'hvacb_notice_log';
		$bookings = $wpdb->prefix . 'hvacb_bookings';
		$confirmed_hook = 'hvacb_booking_confirmed';
		$event_hook = 'hvacb_booking_event';
		$mail_hook = 'pre_wp_mail';
		$attachment_hook = 'phpmailer_init';

		// Collision check: refuse to touch or clean up anything previously present.
		$has_booking = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$bookings} WHERE id = %d", $id
		) );
		if ( ! $database_backed && ( $has_booking || self::count_rows( $items, $id ) || self::count_rows( $notices, $id ) ) ) {
			return array( 'success' => false, 'error' => 'reserved_synthetic_fixture_id_not_empty' );
		}

		// Find precisely the existing anonymous listener registered by BookingMail::register.
		$original_confirmed = $wp_filter[ $confirmed_hook ] ?? null;
		$native_callback = null;
		$native_priority = 50;
		$native_args = 1;
		if ( $original_confirmed instanceof \WP_Hook ) {
			foreach ( $original_confirmed->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$fn = $entry['function'] ?? null;
					if ( ! $fn instanceof \Closure ) { continue;
					}
					$reflection = new \ReflectionFunction( $fn );
					$file = str_replace( '\\', '/', (string) $reflection->getFileName() );
					if ( str_ends_with( $file, '/src/Notifications/BookingMail.php' )
						&& 50 === (int) $priority ) {
						if ( null !== $native_callback ) {
							return array( 'success' => false, 'error' => 'multiple_native_confirmation_listeners' );
						}
						$native_callback = $fn;
						$native_priority = (int) $priority;
						$native_args = (int) ( $entry['accepted_args'] ?? 1 );
					}
				}
			}
		}
		if ( null === $native_callback ) {
			return array( 'success' => false, 'error' => 'native_confirmation_listener_not_found' );
		}

		// For this request only, preserve the native confirmation callback but
		// suppress CRM, marketing, commerce, notifications and other side effects.
		$original_event = $wp_filter[ $event_hook ] ?? null;
		$original_attachment = $wp_filter[ $attachment_hook ] ?? null;
		$was_transaction = false;
		$mode = 'fail';
		$calls = array();
		$interceptor = static function ( $prior, array $args ) use ( &$calls, &$mode ) {
			$calls[] = array(
				'to' => $args['to'] ?? '',
				'subject' => (string) ( $args['subject'] ?? '' ),
				'html' => (string) ( $args['message'] ?? '' ),
				'mode' => $mode,
			);
			return 'success' === $mode;
		};
		$result = array( 'success' => false, 'native_listener_found' => true );
		try {
			$began = $wpdb->query( 'START TRANSACTION' );
			if ( false === $began ) {
				throw new \RuntimeException( 'database_transaction_could_not_start' );
			}
			$was_transaction = true;
			$now = gmdate( 'Y-m-d H:i:s' );
			$start = time() + ( 30 * DAY_IN_SECONDS ); // outside reminder and payment sweep windows
			$fixture_reference = 'HVACB-QA-DB-' . substr( wp_generate_uuid4(), 0, 8 );
			if ( $database_backed ) {
				$booking_inserted = $wpdb->insert( $bookings, array(
					'booking_id' => $fixture_reference,
					'status' => 'success',
					'booking_mode' => 'immediate',
					'source' => 'regression',
					'is_test' => 0,
					'is_enquiry' => 0,
					'marketing_opt_in' => 0,
					'customer_name' => 'Sample <b>Customer</b> & Co',
					'customer_email' => 'hvacb-regression@example.org',
					'customer_phone' => '+10000000000',
					'email_verified' => 0,
					'crm_sync_status' => 'synced',
					'service_location' => 'business',
					'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $start ),
					'ends_at_utc' => gmdate( 'Y-m-d H:i:s', $start + HOUR_IN_SECONDS ),
					'currency' => 'INR',
					'subtotal_minor' => 0, 'total_minor' => 0, 'paid_minor' => 0,
					'payment_state' => 'unpaid',
					'confirmation_status' => 'confirmed',
					'fulfilment_status' => 'not_started',
					'created_at' => $now, 'updated_at' => $now,
				) );
				if ( 1 !== $booking_inserted || (int) $wpdb->insert_id < 1 ) {
					throw new \RuntimeException( 'database_backed_booking_fixture_insert_failed' );
				}
				$id = (int) $wpdb->insert_id;
			}
			$inserted = $wpdb->insert( $items, array(
				'booking_id' => $id,
				'product_id' => 0,
				'variant_id' => null,
				'product_name' => 'HVACB synthetic QA service',
				'quantity' => 1,
				'duration_minutes' => 60,
				'unit_minor' => 0,
				'line_minor' => 0,
				'pricing_mode' => 'fixed',
				'created_at' => $now,
			) );
			if ( 1 !== $inserted ) {
				throw new \RuntimeException( 'synthetic_line_item_insert_failed' );
			}

			$wp_filter[ $confirmed_hook ] = new \WP_Hook();
			add_action( $confirmed_hook, $native_callback, $native_priority, $native_args );
			$wp_filter[ $event_hook ] = new \WP_Hook();
			add_filter( $mail_hook, $interceptor, -999999, 2 );

			$b = array(
				'id' => $id, 'booking_id' => 'HVACB-QA-ROLLBACK-001',
				'customer_email' => 'hvacb-regression@example.org',
				'customer_name' => 'Sample <b>Customer</b> & Co',
				'customer_phone' => '+10000000000',
				'status' => 'success', 'confirmation_status' => 'confirmed',
				'is_test' => 0, 'is_enquiry' => 0, 'marketing_opt_in' => 0,
				'service_location' => 'business', 'service_address' => null,
				'staff_id' => 0, 'staff_source' => '',
				'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $start ),
				'ends_at_utc' => gmdate( 'Y-m-d H:i:s', $start + HOUR_IN_SECONDS ),
				'currency' => 'INR', 'subtotal_minor' => 0,
				'total_minor' => 0, 'discount_minor' => 0,
				'plan_discount_minor' => 0, 'paid_minor' => 0,
				'redeemed_points' => 0, 'entitlement_id' => 0,
				'payment_state' => 'unpaid', 'tax_minor' => 0,
			);
			$booking_readback_ok = ! $database_backed;
			if ( $database_backed ) {
				$from_database = ( new \HVACB\Booking\BookingRepository() )->find( $id );
				$booking_readback_ok = is_array( $from_database )
					&& $fixture_reference === (string) ( $from_database['booking_id'] ?? '' )
					&& 0 === (int) ( $from_database['is_test'] ?? -1 )
					&& 0 === (int) ( $from_database['marketing_opt_in'] ?? -1 );
				if ( ! $booking_readback_ok ) {
					throw new \RuntimeException( 'database_backed_fixture_readback_failed' );
				}
				$b = $from_database;
			}

			// A failed wp_mail must release the once-only claim.
			$mode = 'fail';
			do_action( $confirmed_hook, $b );
			$failed_calls = count( $calls );
			$failed_claims = self::count_rows( $notices, $id );

			// The same native confirmation can be retried after that failure.
			$mode = 'success';
			do_action( $confirmed_hook, $b );
			$accepted_calls = count( $calls );
			$success_claims = self::count_rows( $notices, $id );

			// An identical confirmed event must not attempt another send.
			do_action( $confirmed_hook, $b );
			$duplicate_calls = count( $calls );
			$duplicate_claims = self::count_rows( $notices, $id );

			// Remove only the synthetic claim (still inside the transaction).
			// Owner's disabled setting must then block the event before claiming.
			$cleared = $wpdb->delete( $notices, array(
				'booking_id' => $id, 'kind' => 'confirmed',
			), array( '%d', '%s' ) );
			if ( 1 !== $cleared ) {
				throw new \RuntimeException( 'synthetic_claim_reset_failed' );
			}
			$disable_override = static function () {
				return array( 'confirmed' => 0 );
			};
			add_filter( 'pre_option_hvacb_booking_emails', $disable_override, -999999, 1 );
			try {
				do_action( $confirmed_hook, $b );
				$disabled_calls = count( $calls );
				$disabled_claims = self::count_rows( $notices, $id );
			} finally {
				remove_filter( 'pre_option_hvacb_booking_emails', $disable_override, -999999 );
			}

			// Without that owner override, a test-marked booking is still blocked
			// before wp_mail and before any notice claim.
			$blocked_booking = $b;
			$blocked_booking['is_test'] = 1;
			do_action( $confirmed_hook, $blocked_booking );
			$test_blocked_calls = count( $calls );
			$test_blocked_claims = self::count_rows( $notices, $id );
			$owner_switch_ok = 2 === $disabled_calls && 0 === $disabled_claims;
			$test_guard_ok = 2 === $test_blocked_calls && 0 === $test_blocked_claims;

			$first = $calls[0] ?? array();
			$second = $calls[1] ?? array();
			$target_ok = 2 === $accepted_calls
				&& 'hvacb-regression@example.org' === (string) ( $first['to'] ?? '' )
				&& 'hvacb-regression@example.org' === (string) ( $second['to'] ?? '' );
			$subject_ok = 0 === strpos( (string) ( $second['subject'] ?? '' ), 'Service Request confirmed: ' . (string) $b['booking_id'] );
			$body = (string) ( $second['html'] ?? '' );
			$approved_ok = false !== strpos( $body, 'HVACB synthetic QA service' )
				&& false !== strpos( $body, 'Sample &lt;b&gt;Customer&lt;/b&gt; &amp; Co' )
				&& false === strpos( $body, '[[HVACB:' );
			$calendar_ok = false !== strpos( $body, 'Add to Google Calendar' );
			$failed_retry_ok = 1 === $failed_calls && 0 === $failed_claims
				&& 2 === $accepted_calls && 1 === $success_claims;
			$duplicate_ok = 2 === $duplicate_calls && 1 === $duplicate_claims;
			$pass = $target_ok && $subject_ok && $approved_ok && $calendar_ok
				&& $failed_retry_ok && $duplicate_ok && $owner_switch_ok && $test_guard_ok;

			$result = array(
				'success' => $pass,
				'native_listener_found' => true,
				'email_interceptor_active' => $target_ok,
				'first_send_injected_failure' => 1 === $failed_calls,
				'failure_claim_released' => 0 === $failed_claims,
				'retry_injected_success' => 2 === $accepted_calls,
				'success_claim_retained' => 1 === $success_claims,
				'duplicate_notification_suppressed' => $duplicate_ok,
				'owner_disabled_confirmation_blocked' => $owner_switch_ok,
				'test_booking_guard_blocked' => $test_guard_ok,
				'approved_subject_used' => $subject_ok,
				'approved_body_fields_escaped' => $approved_ok,
				'calendar_link_preserved' => $calendar_ok,
				'wp_mail_invocations_captured' => $duplicate_calls,
				'no_external_mail_attempted' => true,
				'database_backed_fixture_used' => $database_backed,
				'booking_row_readback_verified' => $booking_readback_ok,
				'no_real_booking_created' => true,
				'no_marketing_or_crm_event_emitted' => true,
				'transaction_will_rollback' => true,
			);
		} catch ( \Throwable $e ) {
			$result = array(
				'success' => false, 'error' => 'isolated_native_regression_failed',
				'detail' => substr( $e->getMessage(), 0, 150 ),
				'no_external_mail_attempted' => true,
			);
		} finally {
			// Restore original WP_Hook instances and remove the mail interceptor,
			// including one-shot .ics hooks added while synthetic mail was intercepted.
			remove_filter( $mail_hook, $interceptor, -999999 );
			if ( $original_confirmed instanceof \WP_Hook ) { $wp_filter[ $confirmed_hook ] = $original_confirmed;
			} else { unset( $wp_filter[ $confirmed_hook ] );
			}
			if ( $original_event instanceof \WP_Hook ) { $wp_filter[ $event_hook ] = $original_event;
			} else { unset( $wp_filter[ $event_hook ] );
			}
			if ( $original_attachment instanceof \WP_Hook ) { $wp_filter[ $attachment_hook ] = $original_attachment;
			} else { unset( $wp_filter[ $attachment_hook ] );
			}
			if ( $was_transaction ) { $wpdb->query( 'ROLLBACK' );
			}
			wp_cache_delete( 'hvacb_email_last_sent', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}

		// Verify rollback from the same request, outside its transaction.
		$items_remaining = $id ? self::count_rows( $items, $id ) : 0;
		$claims_remaining = $id ? self::count_rows( $notices, $id ) : 0;
		$bookings_remaining = $id ? (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$bookings} WHERE id = %d", $id
		) ) : 0;
		$result['synthetic_items_remaining'] = $items_remaining;
		$result['synthetic_claims_remaining'] = $claims_remaining;
		$result['synthetic_bookings_remaining'] = $bookings_remaining;
		$result['fixture_cleanup_verified'] = 0 === $items_remaining && 0 === $claims_remaining && 0 === $bookings_remaining;
		$result['success'] = ! empty( $result['success'] ) && $result['fixture_cleanup_verified'];
		return $result;
	}
}
