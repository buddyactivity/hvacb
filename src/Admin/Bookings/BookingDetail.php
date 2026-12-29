<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingStatus;
use HVACB\Booking\LifecycleRules;
use HVACB\Commerce\ReceiptLink;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** One booking: lines and totals, appointment, customer, actions, payment, history. */
final class BookingDetail {





    /** Compact booking-linked Reputation status, rather than duplicating the main case UI. */
    public static function reputation_hint( array $booking ): void {
        if ( ! current_user_can( 'hvacb_manage_bookings' ) ) { return;
        }
        $case = \HVACB\Reputation\Cases::for_booking( (int) $booking['id'] );
        if ( ! $case && 'completed' !== (string) $booking['fulfilment_status'] ) { return;
        }
        echo '<div class="hvacb-card"><h2>' . esc_html__( 'Customer experience', 'hvacb' ) . '</h2>';
        if ( $case ) {
            $url = add_query_arg( array( 'page' => 'hvacb-inbox', 'case' => (int) $case['id'] ), admin_url( 'admin.php' ) );
            echo '<p>' . esc_html__( 'A service issue has been reported:', 'hvacb' ) . ' <strong>' .
                esc_html( ucfirst( str_replace( '_', ' ', $case['status'] ) ) ) . '</strong> · <a href="' .
                esc_url( $url ) . '">' . esc_html__( 'Open resolution case', 'hvacb' ) . '</a></p>';
        } else {
            echo '<p>' . esc_html__( 'Service completed. An eligible verified customer may receive a neutral review invitation when Reputation is enabled.', 'hvacb' ) . '</p>';
        }
        echo '</div>';
    }

	/** The active rules, not hypothetical automation controls or historical guesses. */
	public static function workflow_card( array $b ) {
		$policies = \HVACB\Automation\WorkflowPolicies::get();
		$mode = \HVACB\Automation\WorkflowPolicies::booking_mode( (string) $b['booking_mode'], 'walk_in' === (string) $b['source'] );
		$mode_text = array( 'automatic' => __( 'Automatic confirmation', 'hvacb' ), 'one_tap' => __( 'Secure Owner / Manager one-tap', 'hvacb' ),
			'timed' => __( 'Timed approval, with safety checks', 'hvacb' ), 'manual' => __( 'Manual staff approval', 'hvacb' ) );
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Workflow and approvals', 'hvacb' ) . '</h2><dl class="hvacb-dl">';
		echo '<dt>' . esc_html__( 'Booking acceptance', 'hvacb' ) . '</dt><dd>' . esc_html( ucfirst( str_replace( '_', ' ', (string) $b['confirmation_status'] ) ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Current rule for similar new bookings', 'hvacb' ) . '</dt><dd>' . esc_html( $mode_text[ $mode ] ?? $mode ) . '</dd>';
		if ( 'timed' === $mode && 'requested' === (string) $b['confirmation_status'] ) {
			$args = array( (int) $b['id'], (string) $b['booking_id'], (string) ( $b['starts_at_utc'] ?? '' ), (int) $policies['booking_min_lead_hours'] );
			$next = wp_next_scheduled( \HVACB\Automation\WorkflowBooking::CRON, $args );
			if ( $next ) { echo '<dt>' . esc_html__( 'Timed approval due', 'hvacb' ) . '</dt><dd>' . esc_html( wp_date( 'M j, Y g:i a', $next ) ) . '</dd>';
			}
		}
		$payment_policy = \HVACB\Payments\PaymentSettings::get();
		$pay_modes = array( 'automatic' => __( 'Automatic native settlement only; manual reports require verification', 'hvacb' ),
			'one_tap' => __( 'Owner / Manager one-tap evidence review', 'hvacb' ),
			'timed' => __( 'Timed alert for unverified claims', 'hvacb' ),
			'manual' => __( 'Manual financial review', 'hvacb' ) );
		echo '<dt>' . esc_html__( 'Customer payment report policy', 'hvacb' ) . '</dt><dd>' . esc_html( $pay_modes[ $payment_policy['payment_report_policy'] ] ?? 'Manual review' ) . '</dd>';
		$final_labels = array(
			'automatic' => __( 'Automatic reminders; secure cash receipt confirmation', 'hvacb' ),
			'one_tap' => __( 'Secure cash confirmation without login', 'hvacb' ),
			'timed' => __( 'Secure cash confirmation after configured delay', 'hvacb' ),
			'manual' => __( 'Manual; record cash on this booking', 'hvacb' ),
		);
		echo '<dt>' . esc_html__( 'Remaining-payment policy', 'hvacb' ) . '</dt><dd>' . esc_html( $final_labels[ $payment_policy['final_payment_policy'] ] ?? __( 'Manual', 'hvacb' ) ) . '</dd>';

		$service_modes = array( 'automatic' => __( 'Expected/presumed only; does not confirm actual work', 'hvacb' ),
			'one_tap' => __( 'Assigned staff or Owner/Manager one-tap confirmation', 'hvacb' ),
			'timed' => __( 'Timed expectation/attention; actual work not confirmed', 'hvacb' ),
			'manual' => __( 'Manual authorized confirmation', 'hvacb' ) );
		foreach ( array( 'service_start' => __( 'Service start policy', 'hvacb' ), 'service_complete' => __( 'Service completion policy', 'hvacb' ) ) as $key => $label ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $service_modes[ $policies[ $key ] ] ?? 'Manual' ) . '</dd>';
		}
		if ( 'timed' === $payment_policy['payment_report_policy'] && 'reported' === (string) ( $b['payment_evidence_status'] ?? '' ) ) {
			$args = array( (int) $b['id'], (string) $b['booking_id'], (string) ( $b['payment_reported_at'] ?? '' ) );
			$next = wp_next_scheduled( \HVACB\Automation\WorkflowPayment::DUE, $args );
			if ( $next ) { echo '<dt>' . esc_html__( 'Payment review reminder due', 'hvacb' ) . '</dt><dd>' . esc_html( wp_date( 'M j, Y g:i a', $next ) ) . '</dd>';
			}
		}
		if ( in_array( (string) $b['fulfilment_status'], array( 'in_progress', 'completed' ), true ) ) {
			global $wpdb;
			$actual_started = $wpdb->get_var( $wpdb->prepare(
				"SELECT created_at FROM {$wpdb->prefix}hvacb_booking_activity WHERE business_id = %d AND booking_id = %d AND event_type = %s ORDER BY created_at DESC LIMIT 1",
				(int) $b['business_id'], (int) $b['id'], 'booking_service_actual_start'
			) );
			echo '<dt>' . esc_html__( 'Actual service start', 'hvacb' ) . '</dt><dd>'
				. esc_html( $actual_started ? get_date_from_gmt( (string) $actual_started, 'M j, Y g:i a' ) : __( 'Not recorded for this booking', 'hvacb' ) ) . '</dd>';
		}
		echo '</dl>';
		if ( 'requested' === (string) $b['confirmation_status'] ) {
			global $wpdb;
			$attention = $wpdb->get_row( $wpdb->prepare(
				"SELECT title, message FROM {$wpdb->prefix}hvacb_booking_activity WHERE business_id = %d AND booking_id = %d AND event_type IN ('booking_timed_attention','booking_approval_mail_failed','booking_approval_unrouted') ORDER BY id DESC LIMIT 1",
				(int) $b['business_id'], (int) $b['id']
			), ARRAY_A );
			if ( $attention ) { echo '<p class="hvacb-cell-sub"><strong>' . esc_html( (string) $attention['title'] ) . ':</strong> ' . esc_html( (string) $attention['message'] ) . '</p>';
			}
		}
		echo '<p class="hvacb-cell-sub">' . esc_html__( 'Displayed settings are current business policies and may differ from those active when this booking was created. Payment reports never settle without provider evidence or authorized attestation. Expected or presumed service progress never counts as confirmed completion.', 'hvacb' ) . '</p>';
		if ( current_user_can( 'hvacb_manage_settings' ) ) {
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=hvacb-booking-rules' ) ) . '">' . esc_html__( 'Booking settings', 'hvacb' ) . '</a> &nbsp;·&nbsp; <a href="' . esc_url( admin_url( 'admin.php?page=hvacb-payments' ) ) . '">' . esc_html__( 'Payment settings', 'hvacb' ) . '</a></p>';
		}
		echo '</div>';
	}


	public static function badge( string $label, string $tone ): string {
		return '<span class="hvacb-badge hvacb-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	public static function notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only messages
		if ( isset( $_GET['hvacb_done'] ) ) {
			$do = sanitize_key( wp_unslash( $_GET['hvacb_done'] ) );
			if ( isset( BookingActions::DONE[ $do ] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html( BookingActions::DONE[ $do ] ) . '</p></div>';
			}
		}
		if ( isset( $_GET['hvacb_wait'] ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The invoice is waiting for the customer to confirm their email address. A confirmation email has been sent, and the invoice will go out as soon as they confirm.', 'hvacb' ) . '</p></div>';
		}
		if ( isset( $_GET['hvacb_error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( sanitize_text_field( wp_unslash( rawurldecode( $_GET['hvacb_error'] ) ) ) ) . '</p></div>';
		}
		// phpcs:enable
	}



	/**
	 * Operational service location and the authoritative native billing snapshot,
	 * together where an operator checks the customer. Never infer that a customer
	 * address is also a billing address without a native order or approved quote.
	 */
	public static function addresses_card( array $b, $link ): void {
		$service = json_decode( (string) ( $b['service_address'] ?? '' ), true );
		$service = is_array( $service ) ? $service : array();
		$service_parts = array();
		foreach ( array( 'address_line1', 'address_line2', 'city', 'state', 'postal_code', 'country' ) as $field ) {
			if ( '' !== trim( (string) ( $service[ $field ] ?? '' ) ) ) { $service_parts[] = trim( (string) $service[ $field ] );
			}
		}
		$billing_parts = array();
		$billing_source = '';
		if ( $link && (int) ( $link['order_id'] ?? 0 ) > 0 ) {
			global $wpdb;
			$order_id = (int) $link['order_id'];
			$native = $wpdb->get_row( $wpdb->prepare(
				"SELECT address_1, address_2, city, state, postcode, country FROM {$wpdb->prefix}fct_order_addresses WHERE order_id = %d AND type = 'billing' ORDER BY id DESC LIMIT 1",
				$order_id
			), ARRAY_A );
			if ( is_array( $native ) ) {
				foreach ( array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
					if ( '' !== trim( (string) ( $native[ $field ] ?? '' ) ) ) { $billing_parts[] = trim( (string) $native[ $field ] );
					}
				}
				if ( $billing_parts ) { $billing_source = __( 'Order', 'hvacb' );
				}
			}
		} else {
			$quote = \HVACB\Booking\QuoteDrafts::for_booking( (int) $b['id'] );
			$draft = $quote ? json_decode( (string) ( $quote['billing_json'] ?? '' ), true ) : array();
			if ( is_array( $draft ) ) {
				foreach ( array( 'line1', 'line2', 'city', 'state', 'postcode', 'country' ) as $field ) {
					if ( '' !== trim( (string) ( $draft[ $field ] ?? '' ) ) ) { $billing_parts[] = trim( (string) $draft[ $field ] );
					}
				}
				if ( $billing_parts ) { $billing_source = __( 'Quotation draft', 'hvacb' );
				}
			}
			if ( ! $billing_parts ) {
				$saved = json_decode( (string) ( $b['billing_address'] ?? '' ), true );
				if ( is_array( $saved ) ) {
					foreach ( array( 'address_line1', 'address_line2', 'city', 'state', 'postal_code', 'country' ) as $field ) {
						if ( '' !== trim( (string) ( $saved[ $field ] ?? '' ) ) ) { $billing_parts[] = trim( (string) $saved[ $field ] );
						}
					}
					if ( $billing_parts ) { $billing_source = __( 'Original booking selection — confirm before invoicing', 'hvacb' );
					}
				}
			}
		}
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Service location & billing', 'hvacb' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Service details are used for the visit. Order billing is authoritative for placed orders.', 'hvacb' ) . '</p><dl class="hvacb-dl">';
		echo '<dt>' . esc_html__( 'Service location', 'hvacb' ) . '</dt><dd>'
			. esc_html( 'customer' === (string) $b['service_location'] ? __( 'At the customer', 'hvacb' ) : __( 'At the business', 'hvacb' ) ) . '</dd>';
		if ( 'customer' === (string) $b['service_location'] ) {
			echo '<dt>' . esc_html__( 'Service address', 'hvacb' ) . '</dt><dd>'
				. esc_html( $service_parts ? implode( ', ', $service_parts ) : __( 'Missing — verify before dispatch', 'hvacb' ) ) . '</dd>';
		}
		echo '<dt>' . esc_html__( 'Billing address', 'hvacb' ) . '</dt><dd>'
			. esc_html( $billing_parts ? implode( ', ', $billing_parts ) : __( 'Not recorded on the current native order or quotation', 'hvacb' ) ) . '</dd>';
		if ( ! empty( $b['billing_same_as_service'] ) && 'customer' === (string) $b['service_location'] ) {
			echo '<dt>' . esc_html__( 'Customer billing choice', 'hvacb' ) . '</dt><dd>' . esc_html__( 'Use service address for billing', 'hvacb' ) . '</dd>';
		}
		if ( $billing_source ) { echo '<dt>' . esc_html__( 'Billing source', 'hvacb' ) . '</dt><dd>' . esc_html( $billing_source ) . '</dd>';
		}
		echo '</dl></div>';
	}



	public static function reschedule_form( array $b ) {
		$staff = ( new BookingRepository() )->staff_filter_options();
		echo '<hr><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p><strong>' . esc_html__( 'Reschedule', 'hvacb' ) . '</strong></p>';
		echo '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="reschedule">';
		wp_nonce_field( BookingActions::nonce( (int) $b['id'], 'reschedule' ) );
		echo '<p><input type="date" name="date" required value="' . esc_attr( (string) $b['appointment_date'] ) . '"> <input type="time" name="time" required step="300" value="' . esc_attr( substr( (string) $b['appointment_start_time'], 0, 5 ) ) . '"></p>';
		if ( $staff ) {
			echo '<p><select name="staff_id">';
			foreach ( $staff as $s ) { printf( '<option value="%d"%s>%s</option>', (int) $s['id'], selected( (int) $b['staff_id'], (int) $s['id'], false ), esc_html( $s['name'] ) );
			}
			echo '</select></p>';
		}
		echo '<p class="hvacb-cell-sub">' . esc_html__( 'The new time is checked against the team member\'s schedule before it is saved.', 'hvacb' ) . '</p>';
		echo '<button type="submit" class="button">' . esc_html__( 'Move appointment', 'hvacb' ) . '</button></form>';
	}

	public static function payment_card( array $b, $link ) {
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Order and payment', 'hvacb' ) . '</h2><dl class="hvacb-dl">';
		echo '<dt>' . esc_html__( 'Paid', 'hvacb' ) . '</dt><dd class="hvacb-money">' . esc_html( Currency::format( (int) $b['paid_minor'], $b['currency'] ) . ' / ' . Currency::format( (int) $b['total_minor'], $b['currency'] ) ) . '</dd>';
		if ( $link && $link['order_id'] ) {
			$order_id = (int) $link['order_id'];
			// G2: confirm FluentCart's admin order URL on staging.
			echo '<dt>' . esc_html__( 'Order', 'hvacb' ) . '</dt><dd><a href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/orders/' . $order_id . '/view' ) ) . '">#' . $order_id . '</a></dd>';
			$hash = self::order_hash( $order_id );
			if ( $hash ) { echo '<dt>' . esc_html__( 'Receipt', 'hvacb' ) . '</dt><dd><a href="' . esc_url( ReceiptLink::url( home_url(), $hash ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open receipt', 'hvacb' ) . '</a></dd>';
			}
		} elseif ( $link ) {
			echo '<dt>' . esc_html__( 'Order', 'hvacb' ) . '</dt><dd>' . self::badge( __( 'Needs attention', 'hvacb' ), 'danger' ) . '<span class="hvacb-cell-sub">' . esc_html( (string) $link['last_error'] ) . '</span></dd>';
		} else {
			echo '<dt>' . esc_html__( 'Order', 'hvacb' ) . '</dt><dd>—</dd>';
		}
		echo '<dt>' . esc_html__( 'Payment method', 'hvacb' ) . '</dt><dd>' . esc_html( (string) ( $b['payment_method'] ?: __( 'Not selected', 'hvacb' ) ) ) . '</dd>';
		if ( \HVACB\Payments\PaymentRules::is_prepaid( (string) ( $b['payment_method'] ?? '' ) ) ) {
			$planned = max( 0, (int) ( $b['payment_due_now_minor'] ?? 0 ) );
			$total = max( 0, (int) ( $b['total_minor'] ?? 0 ) );
			$choice = 'partial' === (string) ( $b['payment_choice'] ?? '' ) ? __( 'Advance', 'hvacb' ) : __( 'Full payment', 'hvacb' );
			echo '<dt>' . esc_html__( 'Payment selection', 'hvacb' ) . '</dt><dd>' . esc_html( $choice ) . '</dd>';
			if ( $planned > 0 ) {
				echo '<dt>' . esc_html__( 'Intended payment (not verified)', 'hvacb' ) . '</dt><dd>' . esc_html( Currency::format( $planned, (string) $b['currency'] ) ) . '</dd>';
				echo '<dt>' . esc_html__( 'Balance after intended payment', 'hvacb' ) . '</dt><dd>' . esc_html( Currency::format( max( 0, $total - $planned ), (string) $b['currency'] ) ) . '</dd>';
			}
		}

		$evidence = (string) ( $b['payment_evidence_status'] ?? 'none' );
		if ( ! empty( $b['payment_hold_expires_at'] ) ) {
			echo '<dt>' . esc_html__( 'Unpaid reservation deadline', 'hvacb' ) . '</dt><dd>' . esc_html( get_date_from_gmt( (string) $b['payment_hold_expires_at'], 'M j, Y g:i a' ) ) . '</dd>';
		}
		if ( 'accepted' === $evidence && (int) $b['paid_minor'] < (int) $b['payment_reported_minor'] ) {
			echo '<p class="hvacb-cell-sub"><strong>' . esc_html__( 'Review required:', 'hvacb' ) . '</strong> ' . esc_html__( 'The customer payment report was accepted, but the recorded total is lower than the reported amount. Reconcile the order before taking another payment action.', 'hvacb' ) . '</p>';
		}
		if ( 'none' !== $evidence && '' !== $evidence ) {
			$evidence_text = array(
				'reported' => __( 'Customer reported payment; awaiting review', 'hvacb' ),
				'accepted' => __( 'Staff accepted report; not independently bank-verified', 'hvacb' ),
				'declined' => __( 'Customer report declined', 'hvacb' ),
			);
			echo '<dt>' . esc_html__( 'Customer payment evidence', 'hvacb' ) . '</dt><dd>' . esc_html( $evidence_text[ $evidence ] ?? ucfirst( str_replace( '_', ' ', $evidence ) ) ) . '</dd>';
			if ( (int) ( $b['payment_reported_minor'] ?? 0 ) ) { echo '<dt>' . esc_html__( 'Customer reported', 'hvacb' ) . '</dt><dd>' . esc_html( Currency::format( (int) $b['payment_reported_minor'], (string) $b['currency'] ) ) . '</dd>';
			}
			if ( ! empty( $b['payment_reviewed_at'] ) ) {
				echo '<dt>' . esc_html__( 'Reviewed', 'hvacb' ) . '</dt><dd>' . esc_html( get_date_from_gmt( $b['payment_reviewed_at'], 'M j, Y g:i a' ) ) . '</dd>';
				if ( ! empty( $b['payment_reviewed_by'] ) ) {
					$actor = get_userdata( (int) $b['payment_reviewed_by'] );
					echo '<dt>' . esc_html__( 'Reviewed by', 'hvacb' ) . '</dt><dd>' . esc_html( $actor ? $actor->display_name : '#' . (int) $b['payment_reviewed_by'] ) . '</dd>';
				}
			}
		}
		if ( $link && ! empty( $link['order_id'] ) ) {
			global $wpdb;
			$order_id = (int) $link['order_id'];
			$order = $wpdb->get_row( $wpdb->prepare(
				"SELECT status, type, payment_status, shipping_status, total_amount, total_paid, total_refund, tax_total, currency FROM {$wpdb->prefix}fct_orders WHERE id = %d LIMIT 1",
				$order_id
			), ARRAY_A );
			if ( $order ) {
				echo '<dt>' . esc_html__( 'Order status', 'hvacb' ) . '</dt><dd>' . esc_html( ucfirst( str_replace( '-', ' ', (string) $order['status'] ) ) ) . '</dd>';
				echo '<dt>' . esc_html__( 'Payment status', 'hvacb' ) . '</dt><dd>' . esc_html( ucfirst( str_replace( '-', ' ', (string) $order['payment_status'] ) ) ) . '</dd>';
				echo '<dt>' . esc_html__( 'Paid', 'hvacb' ) . '</dt><dd>' . esc_html( Currency::format( (int) $order['total_paid'], (string) $order['currency'] ) ) . '</dd>';
				if ( (int) $order['total_refund'] ) { echo '<dt>' . esc_html__( 'Refunded', 'hvacb' ) . '</dt><dd>' . esc_html( Currency::format( (int) $order['total_refund'], (string) $order['currency'] ) ) . '</dd>';
				}
			}
			$order_addresses = $wpdb->get_results( $wpdb->prepare(
				"SELECT type, address_1, address_2, city, state, postcode, country FROM {$wpdb->prefix}fct_order_addresses WHERE order_id = %d ORDER BY id ASC LIMIT 4",
				$order_id
			), ARRAY_A );
			$has_service_address = false;
			$service_snapshot = json_decode( (string) ( $b['service_address'] ?? '' ), true );
			$service_snapshot = is_array( $service_snapshot ) ? $service_snapshot : array();
			$address_mismatch = false;
			foreach ( (array) $order_addresses as $address ) {
				$type = (string) ( $address['type'] ?? '' );
				if ( 'shipping' === $type ) {
					$has_service_address = true;
					if ( 'customer' === (string) $b['service_location'] ) {
						foreach ( array( 'address_line1' => 'address_1', 'city' => 'city', 'state' => 'state', 'postal_code' => 'postcode', 'country' => 'country' ) as $book_field => $native_field ) {
							if ( strcasecmp( trim( (string) ( $service_snapshot[ $book_field ] ?? '' ) ), trim( (string) ( $address[ $native_field ] ?? '' ) ) ) !== 0 ) { $address_mismatch = true;
							}
						}
					}
				}
				$fields = array();
				foreach ( array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
					if ( ! empty( $address[ $field ] ) ) { $fields[] = trim( (string) $address[ $field ] );
					}
				}
				if ( $fields ) { echo '<dt>' . esc_html( ucfirst( $type ) . ' — order address' ) . '</dt><dd>' . esc_html( implode( ', ', $fields ) ) . '</dd>';
				}
			}
			if ( $address_mismatch ) {
				echo '<dt>' . esc_html__( 'Order address mismatch', 'hvacb' ) . '</dt><dd>' . esc_html__( 'The shipping address differs from this booking’s chosen service address. Check the native order and its tax.', 'hvacb' ) . '</dd>';
			}
			if ( 'customer' === (string) $b['service_location'] && ! $has_service_address ) {
				echo '<dt>' . esc_html__( 'Order address check', 'hvacb' ) . '</dt><dd>' . esc_html__( 'No order shipping/service-address snapshot found. Verify order address and tax configuration.', 'hvacb' ) . '</dd>';
			}
			$tax_rates = $wpdb->get_results( $wpdb->prepare(
				"SELECT applied.total_tax, applied.order_tax, applied.shipping_tax, rate.name, rate.rate FROM {$wpdb->prefix}fct_order_tax_rate applied LEFT JOIN {$wpdb->prefix}fct_tax_rates rate ON rate.id = applied.tax_rate_id WHERE applied.order_id = %d ORDER BY applied.id",
				$order_id
			), ARRAY_A );
			if ( $tax_rates ) {
				echo '</dl><h3>' . esc_html__( 'Tax breakdown', 'hvacb' ) . '</h3><dl class="hvacb-dl">';
				foreach ( $tax_rates as $rate ) {
					$label = trim( (string) ( $rate['name'] ?? '' ) );
					if ( '' === $label ) { $label = __( 'Tax rate', 'hvacb' );
					}
					if ( isset( $rate['rate'] ) && '' !== (string) $rate['rate'] ) { $label .= ' (' . (string) $rate['rate'] . '%)';
					}
					echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( Currency::format( (int) $rate['total_tax'], (string) $order['currency'] ) ) . '</dd>';
				}
				echo '</dl><dl class="hvacb-dl">';
			}
			$transactions = $wpdb->get_results( $wpdb->prepare(
				"SELECT status, total, payment_method, created_at FROM {$wpdb->prefix}fct_order_transactions WHERE order_id = %d ORDER BY id DESC LIMIT 10",
				$order_id
			), ARRAY_A );
			if ( $transactions ) {
				echo '</dl><h3>' . esc_html__( 'Native payment transactions', 'hvacb' ) . '</h3><ul class="hvacb-timeline">';
				foreach ( $transactions as $t ) {
					echo '<li>' . esc_html( ucfirst( (string) $t['status'] ) . ' · ' . (string) $t['payment_method'] . ' · ' . Currency::format( (int) $t['total'], (string) $b['currency'] ) );
					if ( ! empty( $t['created_at'] ) ) { echo '<time>' . esc_html( get_date_from_gmt( $t['created_at'], 'M j, Y g:i a' ) ) . '</time>';
					}
					echo '</li>';
				}
				echo '</ul><dl class="hvacb-dl">';
			}
		}
		// Keep collection beside the order: owners should never need to hunt through another screen.
		$balance = max( 0, (int) ( $b['total_minor'] ?? 0 ) - (int) ( $b['paid_minor'] ?? 0 ) );
		$order_matches = isset( $order ) && is_array( $order ) &&
			$balance === max( 0, (int) $order['total_amount'] - (int) $order['total_paid'] ) &&
			(string) ( $order['currency'] ?? '' ) === (string) $b['currency'];
		if ( $balance > 0 && ! empty( $link['order_id'] ) && ! $order_matches ) {
			echo '</dl><div class="notice notice-warning inline"><p>' .
				esc_html__( 'The booking balance and order are out of sync. Refresh or review the native order before recording a payment.', 'hvacb' ) .
				'</p></div><dl class="hvacb-dl">';
		}
		if ( $balance > 0 && 'success' === (string) $b['status'] && ! empty( $link['order_id'] )
			&& isset( $order ) && is_array( $order ) && (int) ( $order['total_refund'] ?? 0 ) === 0
			&& $order_matches
			&& ! in_array( (string) ( $order['status'] ?? '' ), array( 'canceled', 'cancelled' ), true )
			&& 'reported' !== (string) ( $b['payment_evidence_status'] ?? '' )
			&& \HVACB\Payments\PaymentReview::authorized( get_current_user_id(), $b ) ) {
			$decimals = Currency::decimals( (string) $b['currency'] );
			$expect      = \HVACB\Payments\PaymentChoice::expected( $b );
			$expect_word = 'partial' === (string) ( $b['payment_choice'] ?? '' ) ? __( 'Advance', 'hvacb' ) : __( 'Payment', 'hvacb' );
			echo '</dl><div class="hvacb-callout"><h3>' . ( $expect['minor'] > 0 ? esc_html( sprintf( __( '%1$s of %2$s is waiting', 'hvacb' ), $expect_word, Currency::format( min( $expect['minor'], $balance ), (string) $b['currency'] ) ) ) : esc_html__( 'Record money received', 'hvacb' ) ) . '</h3>';
			echo '<p class="description">' . esc_html__( 'Use this only after collecting cash, UPI or bank payment. Recording a receipt updates the existing order; it does not charge the customer.', 'hvacb' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( \HVACB\Admin\PaymentsToCheckPage::HOOK ) . '">';
			echo '<input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="return_to_booking" value="1">';
			wp_nonce_field( \HVACB\Admin\PaymentsToCheckPage::HOOK . '_' . (int) $b['id'] );
			echo '<p><label><strong>' . esc_html__( 'Amount received', 'hvacb' ) . '</strong> <input type="number" name="amount" inputmode="decimal" required min="' . esc_attr( number_format( 1 / pow( 10, $decimals ), $decimals, '.', '' ) ) . '" max="' . esc_attr( number_format( $balance / pow( 10, $decimals ), $decimals, '.', '' ) ) . '" step="' . esc_attr( number_format( 1 / pow( 10, $decimals ), $decimals, '.', '' ) ) . '" value="' . esc_attr( number_format( ( $expect['minor'] > 0 ? min( $expect['minor'], $balance ) : $balance ) / pow( 10, $decimals ), $decimals, '.', '' ) ) . '" class="small-text"></label></p>';
			echo '<p><label><strong>' . esc_html__( 'Payment method', 'hvacb' ) . '</strong> <select name="method" required>';
			echo '<option value=""' . selected( $expect['method'], '', false ) . '>' . esc_html__( 'Choose how it was paid', 'hvacb' ) . '</option>';
			foreach ( \HVACB\Admin\PaymentsToCheckPage::METHODS as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '"' . selected( $expect['method'], $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label></p>';
			echo '<button type="submit" class="button button-primary">' . ( $expect['minor'] > 0 ? esc_html( sprintf( __( '%s received', 'hvacb' ), $expect_word ) ) : esc_html__( 'Record received payment', 'hvacb' ) ) . '</button></form></div><dl class="hvacb-dl">';
		}
		echo '</dl>';
		if ( ! empty( $link['order_id'] ) && isset( $order ) && is_array( $order ) &&
			'completed' === (string) ( $b['fulfilment_status'] ?? '' ) &&
			class_exists( '\FluentCart\App\Services\ShipmentService' ) ) {
			try {
				$physical = \FluentCart\App\Services\ShipmentService::getFulfillmentTotals( (int) $link['order_id'] );
			} catch ( \Throwable $e ) {
				$physical = array( 'total' => 1, 'fulfilled' => 0 ); // Fail closed.
			}
			$code = \HVACB\Commerce\OrderCompletionPolicy::status(
				$b,
				array(
					'status' => $order['status'], 'type' => $order['type'],
					'payment_status' => $order['payment_status'], 'shipping_status' => $order['shipping_status'],
					'total' => $order['total_amount'], 'paid' => $order['total_paid'], 'refund' => $order['total_refund'],
				),
				$physical,
				\HVACB\Commerce\OrderCompletionPolicy::settings()['complete_paid_orders']
			);
			$closeout_copy = array(
				'already_closed' => array( __( 'Closed in Orders', 'hvacb' ), __( 'The service, payment and native order are complete.', 'hvacb' ) ),
				'payment_due' => array( __( 'Service complete · payment due', 'hvacb' ), __( 'Keep the service marked completed. Record and verify the balance on this same order before it can close.', 'hvacb' ) ),
				'parts_due' => array( __( 'Payment settled · physical items open', 'hvacb' ), __( 'Confirm installed or delivered physical items in Orders. A fully paid order remains Processing until fulfilment is complete.', 'hvacb' ) ),
				'ready' => array( __( 'Ready to close', 'hvacb' ), __( 'Work, payment and physical fulfilment are complete. Recheck the native order status now.', 'hvacb' ) ),
				'manual' => array( __( 'Manual order closure', 'hvacb' ), __( 'Automatic closure is disabled in Booking Rules. The order can be completed by an authorized owner in Orders.', 'hvacb' ) ),
				'refund_review' => array( __( 'Refund needs review', 'hvacb' ), __( 'A refunded order must not close automatically. Review its actual balance and service status.', 'hvacb' ) ),
			);
			if ( isset( $closeout_copy[ $code ] ) ) {
				$copy = $closeout_copy[ $code ];
				echo '<div class="hvacb-closeout"><strong>' . esc_html( $copy[0] ) . '</strong><p>' . esc_html( $copy[1] ) . '</p>';
				if ( 'ready' === $code && current_user_can( 'hvacb_manage_payments' ) && ! Scope::is_team_member() ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					echo '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="closeout_recheck">';
					wp_nonce_field( BookingActions::nonce( (int) $b['id'], 'closeout_recheck' ) );
					echo '<button class="button button-primary" type="submit">' . esc_html__( 'Close verified order', 'hvacb' ) . '</button></form>';
				}
				if ( 'parts_due' === $code ) {
					echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/orders/' . (int) $link['order_id'] . '/view' ) ) . '">' . esc_html__( 'Open fulfilment', 'hvacb' ) . '</a>';
				}
				echo '</div>';
			}
		}
		echo '<p class="hvacb-cell-sub">' . esc_html__( 'The store is authoritative for recorded payments and refunds. Customer statements alone are not proof of bank receipt.', 'hvacb' ) . '</p></div>';
	}

	/**
	 * A customer who holds a usable plan but did not use it on this booking. The order already exists, and its
	 * total is not changed after the fact, so staff are pointed to the safe route: cancel and book again with the plan.
	 */
	public static function plan_hint( array $b ) {
		if ( ! \HVACB\Plans\PlanService::enabled() || ! empty( $b['entitlement_id'] ) || (int) $b['paid_minor'] > 0
			|| in_array( $b['status'], array( 'cancelled', 'failed' ), true ) || ! empty( $b['completed_at'] ) ) {
			return;
		}
		$mine = array();
		foreach ( \HVACB\Plans\PlanService::customer_views( (string) $b['customer_email'], 0, (string) $b['customer_phone'] ) as $v ) {
			if ( $v['usable'] ) {
				$mine[] = (string) ( $v['rules']['name'] ?? '' ) . ' (' . (int) $v['balance'] . ' ' . \HVACB\Plans\PlanService::unit_word( $v, $v['balance'] ) . ' left)';
			}
		}
		if ( $mine ) {
			echo '<div class="hvacb-callout"><p><strong>' . esc_html( sprintf( /* translators: %s: plan names */ __( 'This customer holds: %s.', 'hvacb' ), implode( ', ', $mine ) ) ) . '</strong> '
				. esc_html__( 'It was not used on this booking. To use it, cancel this booking and create a new one with the plan applied; the order total is never changed after it is created.', 'hvacb' ) . '</p></div>';
		}
	}

	/** An enquiry has no order yet. Staff set the lines; prices come from the catalogue; then they create the order. */
	public static function payment_review_callout( array $b ) {
		echo '<div id="hvacb-payment-review" class="hvacb-callout" role="region" aria-label="' . esc_attr__( 'Reported payment needs verification', 'hvacb' ) . '"><p><strong>' . esc_html( sprintf( __( 'Customer says they paid %s', 'hvacb' ), Currency::format( (int) $b['payment_reported_minor'], $b['currency'] ) ) )
			. ( $b['payment_reported_method'] ? ' (' . esc_html( $b['payment_reported_method'] ) . ')' : '' ) . '.</strong> '
			. esc_html__( 'Check your account, then accept or decline.', 'hvacb' ) . '</p>';
		if ( current_user_can( 'hvacb_manage_payments' ) ) {
			echo '<div class="hvacb-actions">';
			foreach ( array( 'payment_accept' => array( 'Accept payment', 'button-primary' ), 'payment_decline' => array( 'Decline', 'hvacb-danger' ) ) as $do => $meta ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
				wp_nonce_field( BookingActions::nonce( (int) $b['id'], $do ) );
				printf( '<button type="submit" class="button %s">%s</button></form>', esc_attr( $meta[1] ), esc_html( $meta[0] ) );
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * A UPI or bank payment is expected and nobody has said it was paid. A team member passes on the customer's word;
	 * it then waits for the owner like any customer report ("Accept payment"), under the owner's Payments settings.
	 */
	public static function payment_expected_callout( array $b ): void {
		if ( 'success' !== (string) $b['status'] || ! empty( $b['is_test'] ) || ! empty( $b['is_enquiry'] )
			|| in_array( (string) ( $b['payment_evidence_status'] ?? '' ), array( 'reported', 'accepted' ), true )
			|| ! current_user_can( 'hvacb_manage_bookings' ) ) { return;
		}
		$expect = \HVACB\Payments\PaymentChoice::expected( $b );
		if ( $expect['minor'] < 1 ) { return;
		}
		$word = 'partial' === (string) ( $b['payment_choice'] ?? '' ) ? __( 'Advance', 'hvacb' ) : __( 'Payment', 'hvacb' );
		echo '<div id="hvacb-payment-expected" class="hvacb-callout" role="region" aria-label="' . esc_attr__( 'Payment expected', 'hvacb' ) . '"><p><strong>'
			. esc_html( sprintf( /* translators: 1: Advance or Payment, 2: amount */ __( '%1$s of %2$s is expected.', 'hvacb' ), $word, Currency::format( (int) $expect['minor'], (string) $b['currency'] ) ) ) . '</strong> '
			. esc_html__( 'The customer has not said they paid. When they do, press the button. The owner then checks the account and accepts it.', 'hvacb' ) . '</p>';
		echo '<div class="hvacb-actions"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="payment_report">';
		wp_nonce_field( BookingActions::nonce( (int) $b['id'], 'payment_report' ) );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Customer says they have paid', 'hvacb' ) . '</button></form></div></div>';
	}

	/** The History card (collapsed, plain words, newest first). */
	public static function history_card( array $b ) {
		BookingHistory::render( $b );
	}

	public static function crm_card( array $b ) {
		$map = array( 'success' => array( 'Synced', 'success' ), 'pending' => array( 'Waiting', 'muted' ), 'processing' => array( 'Syncing', 'info' ), 'failed' => array( 'Failed', 'danger' ) );
		$s   = $map[ $b['crm_sync_status'] ] ?? array( $b['crm_sync_status'], 'muted' );
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Customer record', 'hvacb' ) . '</h2>' . self::badge( $s[0], $s[1] );
		if ( 'failed' === $b['crm_sync_status'] && $b['crm_last_error'] ) { echo '<p class="hvacb-cell-sub">' . esc_html( $b['crm_last_error'] ) . '</p>';
		}
		echo '<dl class="hvacb-dl">';
		global $wpdb;
		$cid = (int) ( $b['crm_contact_id'] ?? 0 );
		$did = (int) ( $b['crm_deal_id'] ?? 0 );
		if ( $cid ) {
			echo '<dt>' . esc_html__( 'Customer contact', 'hvacb' ) . '</dt><dd>#' . $cid . '</dd>';
			$contact = $wpdb->get_row( $wpdb->prepare(
				"SELECT billing_address_line_1, billing_address_line_2, billing_city, billing_state, billing_zip, billing_country, shipping_address_line_1, shipping_address_line_2, shipping_city, shipping_state, shipping_zip, shipping_country FROM {$wpdb->prefix}bit_crm_contacts WHERE id = %d LIMIT 1",
				$cid
			), ARRAY_A );
			if ( $contact ) {
				if ( 'customer' === (string) $b['service_location'] && ! empty( $b['service_address'] ) && empty( $contact['shipping_address_line_1'] ) ) {
					echo '<dt>' . esc_html__( 'CRM address check', 'hvacb' ) . '</dt><dd>' . esc_html__( 'The contact has no saved service/shipping address. Check CRM synchronization before reusing this address.', 'hvacb' ) . '</dd>';
				}
				foreach ( array( 'billing' => __( 'Contact billing address', 'hvacb' ), 'shipping' => __( 'Contact shipping address', 'hvacb' ) ) as $prefix => $label ) {
					$address = implode( ', ', array_filter( array(
						trim( (string) $contact[ $prefix . '_address_line_1' ] ),
						trim( (string) $contact[ $prefix . '_address_line_2' ] ),
						trim( (string) $contact[ $prefix . '_city' ] ),
						trim( (string) $contact[ $prefix . '_state' ] ),
						trim( (string) $contact[ $prefix . '_zip' ] ),
						trim( (string) $contact[ $prefix . '_country' ] ),
					), 'strlen' ) );
					if ( '' !== $address ) { echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $address ) . '</dd>';
					}
				}
			}
		}
		if ( $did ) {
			echo '<dt>' . esc_html__( 'Deal', 'hvacb' ) . '</dt><dd>#' . $did . '</dd>';
			$deal = $wpdb->get_row( $wpdb->prepare(
				"SELECT stage, status, owner_id FROM {$wpdb->prefix}bit_crm_deals WHERE id = %d LIMIT 1", $did
			), ARRAY_A );
			if ( $deal ) {
				echo '<dt>' . esc_html__( 'Deal stage', 'hvacb' ) . '</dt><dd>' . esc_html( str_replace( '_', ' ', (string) $deal['stage'] ) ) . '</dd>';
				echo '<dt>' . esc_html__( 'Deal status', 'hvacb' ) . '</dt><dd>' . esc_html( (string) $deal['status'] ) . '</dd>';
				if ( (int) $deal['owner_id'] ) {
					$owner = get_userdata( (int) $deal['owner_id'] );
					echo '<dt>' . esc_html__( 'Deal owner', 'hvacb' ) . '</dt><dd>' . esc_html( $owner ? $owner->display_name : '#' . (int) $deal['owner_id'] ) . '</dd>';
				}
			}
		}
		echo '</dl><p class="hvacb-cell-sub">' . esc_html__( 'CRM customer profile and deal stage are separate from service completion and payment status.', 'hvacb' ) . '</p></div>';
	}

	public static function staff_name( int $id ): string {
		foreach ( ( new BookingRepository() )->staff_filter_options() as $s ) { if ( (int) $s['id'] === $id ) { return $s['name'];
		}
		}
		return '';
	}

	public static function order_hash( int $order_id ): string {
		if ( ! class_exists( '\FluentCart\App\Models\Order' ) ) { return '';
		}
		$o = \FluentCart\App\Models\Order::query()->find( $order_id );
		return $o ? (string) ( $o->uuid ?? '' ) : '';
	}
}
