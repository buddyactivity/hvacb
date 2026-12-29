<?php
namespace HVACB\Admin;

use HVACB\Commerce\OrderCompletionPolicy;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Booking rules > "When a job is finished": what happens to payment, physical parts and the
 * FluentCart order when a job is marked complete. Rendering and saving only; the behaviour
 * lives in OrderCompletionPolicy, BookingOrderCompletion and the booking actions.
 */
final class CloseoutSettings {
	/** Copy a saved form into the option array. Unknown values fall back to the defaults. */
	public static function apply( array $cur, array $post ): array {
		$pay   = sanitize_key( (string) ( $post['payment_on_complete'] ?? 'auto' ) );
		$parts = sanitize_key( (string) ( $post['parts_delivery'] ?? 'on_complete_paid' ) );
		$cur['complete_paid_orders'] = ! empty( $post['complete_paid_orders'] ) ? 1 : 0;
		$cur['payment_on_complete']  = in_array( $pay, OrderCompletionPolicy::PAYMENT_MODES, true ) ? $pay : 'auto';
		$cur['parts_delivery']       = in_array( $parts, OrderCompletionPolicy::PARTS_MODES, true ) ? $parts : 'on_complete_paid';
		// Older code still reads this; keep it in step.
		$cur['physical_fulfilment']  = 'manual' === $cur['parts_delivery'] ? 'manual' : 'installed';
		return $cur;
	}

	private static function question( string $name, string $title, string $help, array $opts, string $current, string $default ): void {
		echo '<div class="hvbr-field" data-label="' . esc_attr( $title ) . '"><div class="hvbr-field-label" id="hvbr-l-' . esc_attr( $name ) . '">' . esc_html( $title ) . '</div>';
		echo '<p class="hvbr-help">' . esc_html( $help ) . '</p>';
		echo '<div class="hvbr-tiles hvbr-tiles--3" role="radiogroup" aria-labelledby="hvbr-l-' . esc_attr( $name ) . '" data-name="' . esc_attr( $name ) . '" data-default="' . esc_attr( $default ) . '">';
		foreach ( $opts as $value => $m ) {
			echo '<label class="hvbr-tile"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . checked( $current, (string) $value, false ) . '>'
				. '<span class="hvbr-tile-body"><span class="hvbr-tile-title">' . esc_html( $m[0] );
			if ( (string) $value === $default ) {
				echo ' <em class="hvbr-tag">' . esc_html__( 'Default', 'hvacb' ) . '</em>';
			}
			echo '</span><span class="hvbr-tile-help">' . esc_html( $m[1] ) . '</span></span></label>';
		}
		echo '</div></div>';
	}

	public static function render(): void {
		$s = OrderCompletionPolicy::settings();

		echo '<p class="hvbr-lead">' . esc_html__( 'Choose what happens when your team marks a job complete. Payment and parts are handled separately, so you decide how much is automatic.', 'hvacb' ) . '</p>';

		self::question(
			'payment_on_complete',
			__( '1. Payment', 'hvacb' ),
			__( 'When a job is marked complete, should the payment be recorded too?', 'hvacb' ),
			array(
				'manual' => array( __( 'No, I will record payment separately', 'hvacb' ), __( 'Completing a job does not touch payment. You or your team record it when it arrives.', 'hvacb' ) ),
				'ask'    => array( __( 'Ask whether the balance was collected', 'hvacb' ), __( 'A prompt shows the balance due and asks: was it collected? Yes records it; No leaves it due.', 'hvacb' ) ),
				'auto'   => array( __( 'Yes, mark it as paid automatically', 'hvacb' ), __( 'Best when customers pay on the spot. The remaining balance is recorded as collected at the visit.', 'hvacb' ) ),
			),
			(string) $s['payment_on_complete'],
			'auto'
		);
		echo '<p class="hvbr-warn" data-show-when="payment_on_complete=auto">' . esc_html__( 'Automatic payment records money as received. Use it only if payment is always collected before the technician leaves. It never applies while a customer payment report is waiting for review, after a refund, or when nothing is due.', 'hvacb' ) . '</p>';

		self::question(
			'parts_delivery',
			__( '2. Parts used on the job', 'hvacb' ),
			__( 'For jobs that include physical parts. When should the parts be marked as delivered?', 'hvacb' ),
			array(
				'manual'           => array( __( 'I will mark them delivered myself', 'hvacb' ), __( 'Parts stay "to be delivered" until someone marks them in the order.', 'hvacb' ) ),
				'on_complete'      => array( __( 'Automatically, when the job is marked complete', 'hvacb' ), __( 'Right for technicians who fit the parts during the visit.', 'hvacb' ) ),
				'on_complete_paid' => array( __( 'Automatically, once the job is complete and paid', 'hvacb' ), __( 'Parts wait until both are recorded, in either order.', 'hvacb' ) ),
			),
			(string) $s['parts_delivery'],
			'on_complete_paid'
		);

		echo '<div class="hvbr-field" data-label="' . esc_attr__( 'Closing the order', 'hvacb' ) . '"><div class="hvbr-field-label">' . esc_html__( '3. Closing the order', 'hvacb' ) . '</div>';
		echo '<label class="hvbr-switch-row"><span class="hvbr-switch"><input type="checkbox" name="complete_paid_orders" value="1"' . checked( (bool) $s['complete_paid_orders'], true, false ) . ' data-default="1"><span class="hvbr-slider" aria-hidden="true"></span></span>'
			. '<span class="hvbr-switch-text"><span class="hvbr-switch-title">' . esc_html__( 'Close the order automatically', 'hvacb' ) . '</span><span class="hvbr-help">' . esc_html__( 'When the job is complete, paid, and any parts are delivered. Nothing is closed while a refund or an unpaid balance exists.', 'hvacb' ) . '</span></span></label></div>';

		echo '<div class="hvbr-sub" data-closeout-steps><h3>' . esc_html__( 'What will happen', 'hvacb' ) . '</h3><ol class="hvbr-flow" data-closeout-list></ol></div>';
		echo '<p class="hvbr-help">' . esc_html__( 'Deposits, receipts and reminders stay under Payment settings. Pipeline stages are set in the CRM section.', 'hvacb' ) . '</p>';
	}
}
