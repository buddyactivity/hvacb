<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Optional, mutually exclusive Basic / Recommended / Complete service options.
 *
 * A normal quote has exactly one option and keeps the original snapshot flow.
 * A multi-option quote stores all three independent price/scope snapshots in
 * options_json and in every immutable quote revision. Customer approval pins
 * exactly one option and the sent revision before order creation.
 */
final class QuoteOptions {
	const KEYS = array( 'basic', 'standard', 'premium' );

	public static function enabled( array $quote ): bool {
		$raw = json_decode( (string) ( $quote['options_json'] ?? '' ), true );
		return is_array( $raw ) && count( $raw ) === 3
			&& isset( $raw['basic'], $raw['standard'], $raw['premium'] );
	}

	/**
	 * Detect copied, indistinguishable customer choices. Titles alone are not
	 * a real commercial alternative. Do not allow three identical copies to
	 * be sent to a customer as though the system recommended different repairs.
	 */
	public static function has_duplicated_choices( array $quote ): bool {
		if ( ! self::enabled( $quote ) ) { return false;
		}
		$seen = array();
		foreach ( self::all( $quote ) as $option ) {
			// Different row order does not make the same service scope a new offer.
			$lines = array_values( (array) ( $option['lines'] ?? array() ) );
			usort( $lines, static function ( $one, $two ) {
				return strcmp( wp_json_encode( $one ), wp_json_encode( $two ) );
			} );
			$fingerprint = hash( 'sha256', wp_json_encode( array(
				$lines,
				(int) ( $option['pricing']['total_minor'] ?? -1 ),
				trim( (string) ( $option['public_notes'] ?? '' ) ),
			) ) );
			if ( isset( $seen[$fingerprint] ) ) { return true;
			}
			$seen[$fingerprint] = true;
		}
		return false;
	}

	public static function title( string $key ): string {
		$titles = array(
			'basic' => __( 'Option A', 'hvacb' ),
			'standard' => __( 'Option B', 'hvacb' ),
			'premium' => __( 'Option C', 'hvacb' ),
		);
		return $titles[$key] ?? '';
	}

	public static function all( array $quote ): array {
		if ( self::enabled( $quote ) ) {
			$raw = json_decode( (string) $quote['options_json'], true );
			return array_intersect_key( $raw, array_flip( self::KEYS ) );
		}
		return array(
			'basic' => array(
				'title' => __( 'Service quotation', 'hvacb' ),
				'lines' => QuoteDrafts::lines( $quote ),
				'pricing' => QuoteDrafts::pricing( $quote ),
				'public_notes' => (string) ( $quote['public_notes'] ?? '' ),
			),
		);
	}

	public static function choice( array $quote, string $key = '' ): ?array {
		if ( '' === $key ) { $key = (string) ( $quote['selected_option_key'] ?? '' );
		}
		if ( '' === $key && ! self::enabled( $quote ) ) { $key = 'basic';
		}
		$options = self::all( $quote );
		return isset( $options[$key] ) ? $options[$key] + array( 'key' => $key ) : null;
	}

	/** On customer approval, require explicit option selection in multi-option quotes. */
	public static function valid_selection( array $quote, string $key ): bool {
		if ( self::enabled( $quote ) ) { return in_array( $key, self::KEYS, true );
		}
		return 'basic' === $key;
	}

	public static function reprice_all( array $booking, array $options, array $billing ) {
		if ( count( $options ) !== 3 ) { return new \WP_Error( 'quote_options_incomplete', __( 'All three options must have a price and scope.', 'hvacb' ) );
		}
		$out = array();
		foreach ( self::KEYS as $key ) {
			$option = $options[$key] ?? null;
			$lines = is_array( $option['lines'] ?? null ) ? $option['lines'] : array();
			if ( ! $lines || count( $lines ) > 75 ) { return new \WP_Error( 'quote_option_lines_invalid', __( 'Each option must contain between 1 and 75 items.', 'hvacb' ) );
			}
			$pricing = QuotePricing::preview( $booking, $lines, $billing );
			if ( is_wp_error( $pricing ) ) { return $pricing;
			}
			$out[$key] = array(
				'title' => mb_substr( sanitize_text_field( (string) ( $option['title'] ?? self::title( $key ) ) ), 0, 100 ),
				'lines' => $lines, 'pricing' => $pricing,
				'public_notes' => mb_substr( sanitize_textarea_field( (string) ( $option['public_notes'] ?? '' ) ), 0, 2000 ),
			);
			if ( '' === $out[$key]['title'] ) { return new \WP_Error( 'quote_option_title_empty', __( 'Name each quotation option.', 'hvacb' ) );
			}
		}
		return $out;
	}

	public static function toggle( array $booking, int $actor, int $expected_version, bool $enable ) {
		global $wpdb;
		$quote = QuoteDrafts::for_booking( (int) $booking['id'] );
		if ( ! $quote || 'draft' !== (string) $quote['status']
			|| empty( $booking['is_enquiry'] ) || 'success' !== (string) $booking['status']
			|| ( new BookingRepository() )->order_link( (int) $booking['id'] ) ) {
			return new \WP_Error( 'quote_options_unavailable', __( 'Only an open quotation draft may change its options.', 'hvacb' ) );
		}
		if ( (int) $quote['version'] !== $expected_version ) { return new \WP_Error( 'quote_version_conflict', __( 'Reload the quotation; another edit was saved.', 'hvacb' ) );
		}
		if ( $enable === self::enabled( $quote ) ) { return $quote;
		}
		$options = self::all( $quote );
		$stored = json_decode( (string) ( $quote['billing_json'] ?? '' ), true );
		$billing = is_array( $stored ) ? $stored : array();
		if ( $enable ) {
			$base = $options['basic'];
			$options = array();
			foreach ( self::KEYS as $key ) {
				$options[$key] = array(
					'title' => self::title( $key ),
					'lines' => $base['lines'],
					'pricing' => $base['pricing'],
					'public_notes' => (string) $base['public_notes'],
				);
			}
			$options = self::reprice_all( $booking, $options, $billing );
			if ( is_wp_error( $options ) ) { return $options;
			}
		}
		$options_json = $enable ? wp_json_encode( $options ) : null;
		$now = current_time( 'mysql', true );
		$next = $expected_version + 1;
		$table = $wpdb->prefix . 'hvacb_quotes';
		$wpdb->query( 'START TRANSACTION' );
		$updated = $wpdb->update( $table, array(
			'options_json' => $options_json, 'selected_option_key' => '',
			'version' => $next, 'updated_by' => $actor, 'updated_at' => $now,
		), array( 'id' => (int) $quote['id'], 'version' => $expected_version, 'status' => 'draft' ) );
		if ( 1 !== (int) $updated || ! QuoteDrafts::record_revision(
			(int) $quote['id'], (int) $quote['business_id'], $next,
			(string) $quote['lines_json'], (int) $quote['subtotal_minor'],
			(string) $quote['notes'], $actor, $now, QuoteDrafts::pricing( $quote ),
			$billing, (string) $quote['public_notes'], $options_json
		) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'quote_options_save_failed', __( 'The quotation options could not be saved. Reload and retry.', 'hvacb' ) );
		}
		$wpdb->query( 'COMMIT' );
		return QuoteDrafts::for_booking( (int) $booking['id'] );
	}
}
