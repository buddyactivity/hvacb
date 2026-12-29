<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || exit;

/** The business's payment choices, stored in one option. All rules live in PaymentRules. */
final class PaymentSettings {
	const OPTION = 'hvacb_payments';

	public static function get(): array {
		$raw = get_option( self::OPTION, array() );
		return PaymentRules::normalize( is_array( $raw ) ? $raw : array() );
	}

	public static function save( array $post ): array {
		$clean = PaymentRules::normalize( array(
			'pay_at_visit_enabled' => ! empty( $post['pay_at_visit_enabled'] ) ? 1 : 0,
			'upi_enabled'          => ! empty( $post['upi_enabled'] ) ? 1 : 0,
			'upi_id'               => isset( $post['upi_id'] ) ? sanitize_text_field( (string) $post['upi_id'] ) : '',
			'upi_qr_attachment_id' => ( absint( $post['upi_qr_attachment_id'] ?? 0 ) && wp_attachment_is_image( absint( $post['upi_qr_attachment_id'] ) ) ) ? absint( $post['upi_qr_attachment_id'] ) : 0,
			'upi_phone'            => sanitize_text_field( (string) ( $post['upi_phone'] ?? '' ) ),
			'payee_name'           => isset( $post['payee_name'] ) ? sanitize_text_field( (string) $post['payee_name'] ) : '',
			'bank_enabled'         => ! empty( $post['bank_enabled'] ) ? 1 : 0,
			'bank_details'         => isset( $post['bank_details'] ) ? sanitize_textarea_field( (string) $post['bank_details'] ) : '',
			'hold_minutes'         => isset( $post['hold_minutes'] ) ? (int) $post['hold_minutes'] : 0,
			// A form that does not carry this field keeps the saved value instead of resetting it.
			'online_hold_minutes'  => isset( $post['online_hold_minutes'] ) ? (int) $post['online_hold_minutes'] : (int) self::get()['online_hold_minutes'],
			'payment_report_policy' => sanitize_key( (string) ( $post['payment_report_policy'] ?? 'manual' ) ),
			'payment_review_delay_hours' => (int) ( $post['payment_review_delay_hours'] ?? 12 ),
				'final_payment_policy' => sanitize_key( (string) ( $post['final_payment_policy'] ?? 'manual' ) ),
				'final_payment_delay_minutes' => (int) ( $post['final_payment_delay_minutes'] ?? 60 ),
			'assigned_staff_cash_links' => ! empty( $post['assigned_staff_cash_links'] ) ? 1 : 0,
			'partial_enabled'       => ! empty( $post['partial_enabled'] ) ? 1 : 0,
			'partial_type'          => sanitize_key( (string) ( $post['partial_type'] ?? 'percent' ) ),
			'partial_value'         => isset( $post['partial_value'] ) ? (float) $post['partial_value'] : 20,
			'partial_minimum'       => isset( $post['partial_minimum'] ) ? (float) $post['partial_minimum'] : 100,
			'partial_editable'      => ! empty( $post['partial_editable'] ) ? 1 : 0,
		) );
		update_option( self::OPTION, $clean, false );
		return $clean;
	}

	/** Payee name shown on the UPI app: the setting, else the business name. */
	public static function payee( ?array $s = null ): string {
		$s = $s ?? self::get();
		return '' !== $s['payee_name'] ? $s['payee_name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
